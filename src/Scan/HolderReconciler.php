<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use Illuminate\Support\Facades\DB;

/**
 * SCAN step 2: the holder clean-up, per row, each in its own transaction
 * with the location row and the project row locked. Phase 7 provides the
 * orphan step (project absent or trashed → delete the location row — an
 * orphan after a removal on another node); the `Superseded`, `HoldsStale`
 * and `Holds`-with-higher-record-epoch steps land with the move (a later
 * task).
 *
 * It deletes database rows only: no file is opened, listed or touched, and
 * no git runs. It does not wait for claims: a check in flight on a row it
 * deleted finds no location at its fence and discards its result.
 *
 * `reconcileRow()` is also called by `ProjectAdder` (and, later,
 * `ProjectMover`) on a `path_hash` collision, so an orphan row never blocks
 * a re-add until the next sweep (U8).
 */
final class HolderReconciler
{
    /**
     * The per-row clean-up. In its own transaction (a savepoint when the
     * caller is already in one, e.g. the add's transaction) with the
     * location row and the project row locked: the project absent or
     * trashed deletes the location row.
     */
    public static function reconcileRow(string $nodeId, string $projectId): void
    {
        DB::transaction(function () use ($nodeId, $projectId): void {
            $row = ProjectLocation::where('node_id', $nodeId)
                ->where('project_id', $projectId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                return;
            }

            $record = Project::withTrashed()->where('id', $projectId)->lockForUpdate()->first();
            if ($record === null || $record->trashed()) {
                $row->delete();
            }
        });
    }

    /**
     * SCAN step 2 over every location row of this node, each row in its own
     * transaction (one row's failure does not stop the clean-up of the
     * others).
     */
    public static function reconcile(string $nodeId): void
    {
        $projectIds = ProjectLocation::where('node_id', $nodeId)->pluck('project_id')->all();

        foreach ($projectIds as $projectId) {
            self::reconcileRow($nodeId, $projectId);
        }
    }
}
