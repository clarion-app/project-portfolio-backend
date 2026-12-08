<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Support\Facades\DB;

/**
 * User actions on a project (FR-027, FR-028, FR-029). Check now, pause and
 * resume run on the holding node only (409 not_on_this_node / needs_re_add,
 * R10, R11); rename and remove work whether or not this node holds the
 * project (bridged fields, R10).
 */
final class ProjectActions
{
    /**
     * FR-007: rename is a bridged field, so it works whether or not this node
     * holds the project. The name is trimmed and cut to 120 by the model
     * (TextCut::line); the directory is unchanged.
     */
    public static function rename(Project $project, string $name): void
    {
        $project->name = $name;
        $project->save();
    }

    /**
     * FR-027: check now. Refused 409 not_on_this_node / needs_re_add and
     * 409 paused; on the holding node it makes the project due now and
     * queues the check (afterCommit).
     */
    public static function checkNow(Project $project): void
    {
        self::holdingRow($project);

        if ($project->paused) {
            throw new ActionRefusal('paused');
        }

        self::dueNow($project);
    }

    /**
     * FR-028: pause (idempotent). Refused 409 not_on_this_node /
     * needs_re_add; sets the bridged paused mark.
     */
    public static function pause(Project $project): void
    {
        self::holdingRow($project);

        $project->paused = true;
        $project->save();
    }

    /**
     * FR-028: resume (idempotent). Refused 409 not_on_this_node /
     * needs_re_add; clears the paused mark, makes the project due now and
     * queues the check (afterCommit).
     */
    public static function resume(Project $project): void
    {
        self::holdingRow($project);

        $project->paused = false;
        $project->save();
        self::dueNow($project);
    }

    /**
     * FR-029: remove. Allowed on any node (R10): in one transaction, delete
     * this node's location row (if any) and soft-delete the record (the
     * bridge publishes the deletion). Nothing on disk is touched; the other
     * nodes' location rows are left — their sweep drops the orphans (the
     * holder clean-up). A check in flight on a deleted row finds no location
     * at its fence and discards its result.
     */
    public static function remove(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $thisNode = NodeIdentity::current();
            if ($thisNode !== null) {
                $row = ProjectLocation::where('node_id', $thisNode)
                    ->where('project_id', $project->id)
                    ->lockForUpdate()
                    ->first();
                if ($row !== null) {
                    $row->delete();
                }
            }

            $project->delete();
        });
    }

    /**
     * The holding check the actions share (R10, R11): the project must be
     * held on this node — a location row whose verdict is Holds or
     * HoldsStale. Held here with no location row is 409 needs_re_add;
     * otherwise 409 not_on_this_node.
     */
    private static function holdingRow(Project $project): ProjectLocation
    {
        $thisNode = NodeIdentity::current();
        $row = $thisNode !== null
            ? ProjectLocation::where('node_id', $thisNode)->where('project_id', $project->id)->first()
            : null;

        if ($row !== null && $thisNode !== null) {
            $verdict = Holding::verdict($project, $row, $thisNode);
            if ($verdict === HoldingVerdict::Holds || $verdict === HoldingVerdict::HoldsStale) {
                return $row;
            }

            throw new ActionRefusal('not_on_this_node');
        }

        if ($thisNode !== null && $project->node_id === $thisNode) {
            throw new ActionRefusal('needs_re_add');
        }

        throw new ActionRefusal('not_on_this_node');
    }

    /**
     * Due now with check_requested_at = now, and the check queued after the
     * surrounding transaction commits (API: "queued by add, move, check now
     * and resume (afterCommit)").
     */
    private static function dueNow(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $thisNode = NodeIdentity::current();
            $row = ProjectLocation::where('node_id', $thisNode)
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->first();
            // holdingRow() guaranteed the row exists and is held here.
            $row->next_check_at = now();
            $row->check_requested_at = now();
            $row->save();

            CheckProjectJob::dispatch($project->id)->afterCommit();
        });
    }
}
