<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Http\ProjectNotFound;
use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Scan\HolderReconciler;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use ClarionApp\ProjectPortfolio\Support\LockConflicts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Moving a project to this node, or pointing it at another directory on this
 * node. The request rule, the node id, the owner-scoped
 * lookup and the add path checks have already passed (the controller runs
 * them in the add order); this runs the database steps in one transaction:
 *
 * 1. Lock this node's own location row for the project, then re-read the
 *    record owner-scoped under a row lock (two moves of the same project
 *    serialise here). The rows are taken in the order every writer takes
 *    them (location, then project: the scan writer, the holder clean-up,
 *    removal, and the description and note writers), so a move racing a
 *    writer waits for it instead of deadlocking. With no own row there is
 *    nothing a writer can hold, and the record is locked first, so two
 *    moves of the same project here wait on the record rather than both
 *    holding the gap their new rows are inserted into.
 * 2. This node holds the project (verdict Holds or HoldsStale) at the same
 *    real path → already_held_here. A different path repoints.
 * 3. Delete this node's own location row for this project, if any (a
 *    Superseded leftover, or the held row being repointed), so it never
 *    counts as a duplicate when the project comes back to its old path.
 * 4. Any other location row of this node at the same real path, after
 *    HolderReconciler::reconcileRow() has dropped an orphan or Superseded
 *    one → already_added. The transaction rolls back, restoring step 3.
 * 5. One record save (one publish): the holder triple from this node and
 *    the path, the directory name, paused and missing cleared. Id, owner,
 *    name and facts are kept.
 * 6. A new location row due now; the check is queued after commit.
 *
 * A try the engine rolls back on a deadlock or a snapshot conflict is
 * run again from the start (`LockConflicts::retry()`).
 *
 * Nothing on disk is touched, and the old node is never contacted: its own
 * sweep drops its row when it sees the stronger claim.
 */
final class ProjectMover
{
    /**
     * @throws ActionRefusal       already_held_here
     * @throws AlreadyAddedRefusal the path is another project's on this node
     * @throws ProjectNotFound     the project is not the owner's or is gone (removed after the caller's own lookup)
     */
    public static function move(string $nodeId, string $userId, string $projectId, string $realPath): Project
    {
        return LockConflicts::retry(static fn (): Project => self::attempt($nodeId, $userId, $projectId, $realPath));
    }

    /**
     * One try at the move. Whether this node has its own row is read
     * before the transaction opens: a plain read inside it would fix its
     * snapshot, and the engine then refuses the locking read of a row a
     * writer changed meanwhile (1020, "Record has changed since last
     * read"). The row can appear or disappear between that read and the
     * locks (another move of the project to this node, a removal, the
     * holder clean-up); a lock order chosen from a stale read can then
     * deadlock, and the engine rolls the whole try back, so move() runs
     * it again with a fresh read.
     */
    private static function attempt(string $nodeId, string $userId, string $projectId, string $realPath): Project
    {
        $pathHash = hash('sha256', $realPath);
        $hasOwnRow = ProjectLocation::where('node_id', $nodeId)->where('project_id', $projectId)->exists();

        try {
            return DB::transaction(static function () use ($nodeId, $userId, $projectId, $realPath, $pathHash, $hasOwnRow): Project {
                [$own, $record] = self::lockRows($nodeId, $userId, $projectId, $hasOwnRow);

                // A move to another directory on this node keeps the
                // project's pull switch; a move from another node starts
                // with pulling on. No other pull state is carried: it
                // described the old directory.
                $pullEnabled = true;
                if ($own !== null) {
                    $verdict = Holding::verdict($record, $own, $nodeId);
                    $holds = $verdict === HoldingVerdict::Holds || $verdict === HoldingVerdict::HoldsStale;
                    if ($holds && $own->path_hash === $pathHash) {
                        throw new ActionRefusal('already_held_here');
                    }
                    if ($holds) {
                        $pullEnabled = (bool) $own->pull_enabled;
                    }

                    $own->delete();
                }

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

                $record->node_id = $nodeId;
                $record->location_key = LocationKey::for($nodeId, $realPath);
                $record->holder_epoch = HolderEpoch::next($record->holder_epoch === null ? null : (int) $record->holder_epoch);
                $record->directory_name = basename($realPath);
                $record->paused = false;
                $record->missing = false;
                $record->save();

                $location = new ProjectLocation([
                    'node_id'            => $nodeId,
                    'project_id'         => $record->id,
                    'holder_epoch'       => (int) $record->holder_epoch,
                    'path'               => $realPath,
                    'path_hash'          => $pathHash,
                    'next_check_at'      => now(),
                    'check_requested_at' => now(),
                    // The hourly rule for change notes also counts from
                    // the move (then from this row's first check), so the
                    // new holder writes no note within the hour of a note
                    // the old holder wrote that has not reached it yet.
                    'note_hour_from'     => now(),
                    'pull_enabled'       => $pullEnabled,
                ]);
                $location->save();

                CheckProjectJob::dispatch($record->id)->afterCommit();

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
     * This node's own location row (if any) and the owner-scoped record,
     * both locked, the location row first when it existed just before the
     * transaction (step 1). No plain read may come before these locking
     * reads inside the transaction.
     *
     * @return array{0: ?ProjectLocation, 1: Project}
     */
    private static function lockRows(string $nodeId, string $userId, string $projectId, bool $hasOwnRow): array
    {
        $own = static fn () => ProjectLocation::where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->lockForUpdate()
            ->first();
        $record = static fn (): Project => Project::where('user_id', $userId)->lockForUpdate()->find($projectId)
            ?? throw new ProjectNotFound();

        if ($hasOwnRow) {
            $location = $own();
            if ($location !== null) {
                return [$location, $record()];
            }
        }

        $project = $record();

        return [$own(), $project];
    }

    /** The (node_id, path_hash) unique violation from a concurrent add or move of the same path. */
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
}
