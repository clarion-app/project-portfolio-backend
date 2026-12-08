<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Scan\HolderReconciler;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;

/**
 * R2: adding a project, in one transaction. The path checks (PathChecks) have
 * already passed; this decides the node-wide duplicate rule and the record.
 *
 * 1. A location row for this node with the same path_hash → already_added
 *    (the (node_id, path_hash) unique index is the safety net for a
 *    concurrent add; a violation is caught and answered already_added).
 *    HolderReconciler::reconcileRow() first drops a colliding row whose
 *    project is absent or trashed (an orphan after a removal, U8), so a
 *    re-add before the next sweep is accepted at once.
 * 2. A live record with this node's location_key:
 *    - none → create a new record (random id, the holder triple, the name
 *      defaulting to the directory name, the initial kind, first_seen_at now).
 *      A trashed record is never restored (re-adding after removal is a new
 *      project, FR-029).
 *    - live, naming this node and owned by the current user → adopt it (the
 *      per-node row was lost, e.g. a restore from the chain): keep id, name
 *      and facts, and recreate the location row with the record's epoch.
 *    - otherwise (owned by another user) → already_added.
 * 3. The location row is due now with check_requested_at = now; the check is
 *    queued after commit.
 */
final class ProjectAdder
{
    public static function add(string $nodeId, string $userId, string $realPath): Project
    {
        $pathHash = hash('sha256', $realPath);

        try {
            return DB::transaction(static function () use ($nodeId, $userId, $realPath, $pathHash): Project {
                // U8: a colliding row whose project is absent or trashed is
                // an orphan (a removal on another node, or this node's own
                // whose sweep has not run yet): drop it inline, so the
                // re-add is accepted at once (the next sweep would drop it
                // anyway). A colliding row with a live project stays, and
                // the refusal below answers already_added.
                $colliding = ProjectLocation::where('node_id', $nodeId)
                    ->where('path_hash', $pathHash)
                    ->pluck('project_id')
                    ->all();
                foreach ($colliding as $collidingId) {
                    HolderReconciler::reconcileRow($nodeId, $collidingId);
                }

                if (ProjectLocation::where('node_id', $nodeId)->where('path_hash', $pathHash)->exists()) {
                    throw new AlreadyAddedRefusal();
                }

                $key = LocationKey::for($nodeId, $realPath);
                $existing = Project::where('location_key', $key)->orderByDesc('holder_epoch')->first();

                if ($existing !== null) {
                    if ($existing->node_id === $nodeId && $existing->user_id === $userId) {
                        self::reestablish($existing);
                        self::createLocation($nodeId, $existing->id, (int) $existing->holder_epoch, $realPath, $pathHash);

                        return $existing;
                    }

                    throw new AlreadyAddedRefusal();
                }

                $record = new Project([
                    'user_id'        => $userId,
                    'node_id'        => $nodeId,
                    'location_key'   => $key,
                    'holder_epoch'   => HolderEpoch::next(null),
                    'name'           => basename($realPath),
                    'directory_name' => basename($realPath),
                    'kind'           => self::initialKind($realPath),
                    'first_seen_at'  => now(),
                ]);
                $record->save();

                self::createLocation($nodeId, $record->id, (int) $record->holder_epoch, $realPath, $pathHash);

                return $record;
            });
        } catch (QueryException $e) {
            if (self::isUniqueViolation($e)) {
                throw new AlreadyAddedRefusal();
            }

            throw $e;
        }
    }

    /**
     * The (node_id, path_hash) unique violation is the safety net for a
     * concurrent add (the exists() check above is not a lock on the real
     * engine). The underlying PDOException carries the SQLSTATE: 23000 is
     * the unique-key violation on MariaDB/MySQL and SQLite (the 1062 message
     * is matched as a fallback, the way the framework's MySqlConnection does).
     */
    private static function isUniqueViolation(QueryException $e): bool
    {
        $previous = $e->getPrevious();

        if ($previous === null) {
            return false;
        }

        if (str_starts_with((string) $previous->getCode(), '2300')) {
            return true;
        }

        return (bool) preg_match('#Integrity constraint violation: 1062#i', $previous->getMessage());
    }

    /**
     * The location row, due now with check_requested_at = now. The check is
     * queued after the surrounding transaction commits, so a rolled-back add
     * queues nothing.
     */
    private static function createLocation(string $nodeId, string $projectId, int $holderEpoch, string $realPath, string $pathHash): void
    {
        $location = new ProjectLocation([
            'node_id'            => $nodeId,
            'project_id'         => $projectId,
            'holder_epoch'       => $holderEpoch,
            'path'               => $realPath,
            'path_hash'          => $pathHash,
            'next_check_at'      => now(),
            'check_requested_at' => now(),
        ]);
        $location->save();

        CheckProjectJob::dispatch($projectId)->afterCommit();
    }

    /**
     * Adopt: re-establish the record locally in canonical form. Every fact is
     * kept (id, name, and every value unchanged); only the datetime
     * serialization is normalized — a record restored from the chain may carry
     * ISO-8601 datetimes, and the local copy is re-saved in the database's
     * native form. Eloquent's dirty check compares datetimes by instant, so a
     * plain save() would be a no-op; the originals are reset for the touched
     * keys to force the write.
     */
    private static function reestablish(Project $record): void
    {
        $dateKeys = array_keys(
            array_filter($record->getCasts(), static fn (string $cast): bool => $cast === 'datetime')
        );

        foreach ($dateKeys as $key) {
            if ($record->getAttribute($key) !== null) {
                $record->setAttribute($key, $record->getAttribute($key));
            }
        }

        $resetOriginals = function (array $keys): void {
            foreach ($keys as $key) {
                unset($this->original[$key]);
            }
        };
        Closure::bind($resetOriginals, $record, Project::class)($dateKeys);

        $record->save();
    }

    /**
     * The initial kind, a read-only presence peek for `.git` (a file or a
     * directory). The first check recomputes the kind afresh (research R6),
     * so this is only the value shown until then.
     */
    private static function initialKind(string $realPath): string
    {
        return (is_dir($realPath.'/.git') || is_file($realPath.'/.git')) ? 'git' : 'plain';
    }
}
