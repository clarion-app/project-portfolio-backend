<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Scan\HolderReconciler;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Moving a project to this node, or pointing it at another directory on this
 * node (research R16). The request rule, the node id, the owner-scoped
 * lookup and the add path checks have already passed (the controller runs
 * them in the add order); this runs the database steps in one transaction:
 *
 * 1. Re-read the record owner-scoped under a row lock (two moves of the same
 *    project serialise here).
 * 2. This node holds the project (verdict Holds or HoldsStale) at the same
 *    real path → already_held_here. A different path repoints (U2).
 * 3. Delete this node's own location row for this project, if any (a
 *    Superseded leftover, or the held row being repointed), so it never
 *    counts as a duplicate when the project comes back to its old path
 *    (FR-042).
 * 4. Any other location row of this node at the same real path, after
 *    HolderReconciler::reconcileRow() has dropped an orphan or Superseded
 *    one → already_added. The transaction rolls back, restoring step 3.
 * 5. One record save (one publish): the holder triple from this node and
 *    the path, the directory name, paused and missing cleared. Id, owner,
 *    name and facts are kept.
 * 6. A new location row due now; the check is queued after commit.
 *
 * Nothing on disk is touched, and the old node is never contacted: its own
 * sweep drops its row when it sees the stronger claim (research R17).
 */
final class ProjectMover
{
    /**
     * @throws ActionRefusal       already_held_here
     * @throws AlreadyAddedRefusal the path is another project's on this node
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException the project is gone
     */
    public static function move(string $nodeId, string $userId, string $projectId, string $realPath): Project
    {
        $pathHash = hash('sha256', $realPath);

        try {
            return DB::transaction(static function () use ($nodeId, $userId, $projectId, $realPath, $pathHash): Project {
                $record = Project::where('user_id', $userId)->lockForUpdate()->findOrFail($projectId);

                $own = ProjectLocation::where('node_id', $nodeId)
                    ->where('project_id', $projectId)
                    ->lockForUpdate()
                    ->first();

                if ($own !== null) {
                    $verdict = Holding::verdict($record, $own, $nodeId);
                    $holds = $verdict === HoldingVerdict::Holds || $verdict === HoldingVerdict::HoldsStale;
                    if ($holds && $own->path_hash === $pathHash) {
                        throw new ActionRefusal('already_held_here');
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
