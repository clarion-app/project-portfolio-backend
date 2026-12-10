<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;

/**
 * The database gates of a claimed pull, read after the claim and again
 * just before the update (plain reads):
 *
 * - the row is still there and carries this attempt, and the project is
 *   live and still held here (`heldHere()`): otherwise `release` (no
 *   result: the project was removed or moved, and its new holder owns the
 *   state). The pre-update check releases the same way;
 * - pulling is on for the node and for the project, and the project is a
 *   git repository that is neither paused nor missing: otherwise `stopped`.
 */
final class PullGates
{
    public const OK = 'ok';

    public const RELEASE = 'release';

    public const STOPPED = 'stopped';

    /** @return array{0: string, 1: ?ProjectLocation} the verdict, and the row unless it is `release` */
    public static function check(string $nodeId, string $projectId, string $attemptId): array
    {
        $row = ProjectLocation::where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->first();
        if ($row === null || $row->pull_attempt_id !== $attemptId) {
            return [self::RELEASE, null];
        }

        $project = Project::withTrashed()->where('id', $projectId)->first();
        if ($project === null || $project->trashed()) {
            return [self::RELEASE, null];
        }
        if (! self::heldHere($project, $row, $nodeId)) {
            return [self::RELEASE, null];
        }

        if (! PullSettings::nodeEnabled()
            || (bool) $project->paused
            || (bool) $project->missing
            || $project->kind !== 'git'
            || ! (bool) $row->pull_enabled
        ) {
            return [self::STOPPED, $row];
        }

        return [self::OK, $row];
    }

    /**
     * This node still holds the project through $row: the record names
     * this node, and its claim does not supersede the row's. A record that
     * names another node (the project was moved there) is not held here,
     * even when its claim looks older than the row's.
     */
    public static function heldHere(Project $project, ProjectLocation $row, string $nodeId): bool
    {
        return (string) $project->node_id === $nodeId
            && Holding::verdict($project, $row, $nodeId) !== HoldingVerdict::Superseded;
    }
}
