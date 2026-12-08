<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;

/**
 * SCAN step 2: the holder clean-up (research R17), per row, each in its own
 * transaction with the location row and the project row locked:
 *
 * - project absent or trashed → delete the location row (an orphan after a
 *   removal on another node);
 * - verdict `Superseded` → delete the location row (the project was moved
 *   to another node, or repointed here and this row is a leftover);
 * - verdict `HoldsStale` → reassert: one save of the record's holder triple
 *   from this node's row (one publish), and the row due now so the stale
 *   facts are replaced by a check in the same run;
 * - verdict `Holds` with the record's epoch higher than the row's → raise
 *   the row's epoch (a per-node write, no publish). This is the only place
 *   the row's epoch is raised; `Holding::verdict()` is pure (U9).
 *
 * It writes database rows only: no file is opened, listed or touched, and
 * no git runs. It does not wait for claims: a check in flight on a row it
 * deleted finds no location at its fence and discards its result.
 *
 * `reconcileRow()` is also called by `ProjectAdder` and `ProjectMover` on a
 * `path_hash` collision, so an orphan or `Superseded` row never blocks a
 * re-add or a move until the next sweep (U8).
 */
final class HolderReconciler
{
    /**
     * The per-row clean-up. In its own transaction (a savepoint when the
     * caller is already in one, e.g. the add's or the move's) with the
     * location row and the project row locked.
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

                return;
            }

            switch (Holding::verdict($record, $row, $nodeId)) {
                case HoldingVerdict::Superseded:
                    $row->delete();
                    break;

                case HoldingVerdict::HoldsStale:
                    $record->node_id = $nodeId;
                    $record->location_key = LocationKey::for($nodeId, (string) $row->path);
                    $record->holder_epoch = (int) $row->holder_epoch;
                    $record->save();
                    $row->next_check_at = now();
                    // The record now carries another node's facts: the
                    // check that follows must replace them at once, not
                    // hold them for this node's publish hour (FR-040, R3).
                    $row->coalesced_publish_at = null;
                    $row->save();
                    break;

                case HoldingVerdict::Holds:
                    if ((int) $record->holder_epoch > (int) $row->holder_epoch) {
                        $row->holder_epoch = (int) $record->holder_epoch;
                        $row->save();
                    }
                    break;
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
