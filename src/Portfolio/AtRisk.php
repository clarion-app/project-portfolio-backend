<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Models\Project;

/**
 * DM: a project is at risk when kind = git, git_uncommitted > 0,
 * git_uncommitted_since is older than 7 days (strictly — exactly 7 days
 * is not), and the project is not missing. Stale uncommitted work is the
 * signal; plain projects, clean trees and missing projects are not.
 */
final class AtRisk
{
    public static function of(Project $project, CarbonInterface $now): bool
    {
        if ($project->kind !== 'git') {
            return false;
        }

        if ($project->missing) {
            return false;
        }

        if ($project->git_uncommitted === null || $project->git_uncommitted <= 0) {
            return false;
        }

        $since = $project->git_uncommitted_since;

        if ($since === null) {
            return false;
        }

        return $since->copy()->addDays(7)->lessThan($now);
    }
}
