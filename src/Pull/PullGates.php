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
 *   live and still held here: otherwise `release` (no result: the project
 *   was removed or moved, and its new holder owns the state);
 * - pulling is on for the node and for the project, and the project is a
 *   git repository that is neither paused nor missing: otherwise `stopped`.
 */
final class PullGates
{
    public const OK = 'ok';

    public const RELEASE = 'release';

    public const STOPPED = 'stopped';

    /** @return array{0: string, 1: ?ProjectLocation} the verdict, and the row when it is ok */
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
        if (Holding::verdict($project, $row, $nodeId) === HoldingVerdict::Superseded) {
            return [self::RELEASE, null];
        }

        if (! PullSettings::nodeEnabled()
            || (bool) $project->paused
            || (bool) $project->missing
            || $project->kind !== 'git'
            || ! (bool) $row->pull_enabled
        ) {
            return [self::STOPPED, null];
        }

        return [self::OK, $row];
    }
}
