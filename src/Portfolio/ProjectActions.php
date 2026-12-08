<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Models\Project;

/**
 * User actions on a project. Phase 3 provides rename only; check now, pause,
 * resume and remove land in a later task.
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
}
