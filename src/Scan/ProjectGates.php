<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;

/**
 * Steps 1-5 of one check: the gates a project's directory must pass
 * before anything in it is read. The scan's checker and the description
 * material reader both open a project through here, so one code path
 * decides what may be read. Never writes.
 */
final class ProjectGates
{
    public static function open(ProjectLocation $row): GateResult
    {
        $refused = self::pathGate($row);
        if ($refused !== null) {
            return $refused;
        }

        $path = (string) $row->path;

        $deadline = microtime(true) + (float) config('project-portfolio.check_seconds', 20);
        $runner = new GitRunner($deadline);

        // 5. The kind.
        $gitSt = @lstat($path.'/.git');
        $hasGit = $gitSt !== false
            && in_array($gitSt['mode'] & 0170000, [0040000, 0100000, 0120000], true);

        if ($hasGit) {
            try {
                $repo = $runner->detect($path);

                return GateResult::open($path, 'git', $repo, $runner, $deadline);
            } catch (GitFailure $e) {
                if ($e->code() === 'git_outside_allowed') {
                    return GateResult::refused('git_outside_allowed');
                }
                // A real .git directory that git cannot read (another
                // account's repository, a corrupt one) is an error on the
                // project, never a silent switch to plain.
                // A stray .git file or link that is not a repository is
                // plain.
                if (($gitSt['mode'] & 0170000) === 0040000) {
                    return GateResult::refused($e->code());
                }
                // git could not confirm $path as the repository root (the
                // top level is elsewhere, or .git is not a repository):
                // plain.
            }
        }

        return GateResult::open($path, 'plain', null, $runner, $deadline);
    }

    /**
     * Steps 1-4: the path gate, shared by the scan, the description
     * material reader and the pull. Null when the directory passes; else
     * the refusal (`outside_allowed`, `relocated`, `unreadable`) or
     * missing. Starts no process and reads nothing inside the directory.
     */
    public static function pathGate(ProjectLocation $row): ?GateResult
    {
        $path = (string) $row->path;

        // 1. The stored path (the real path recorded when it was added or
        // moved) is inside the allowed roots. It is judged as
        // stored, not resolved, so a folder moved out of the roots and
        // linked back is "relocated" (step 2), not outside the roots. When
        // the root entry is itself the replaced directory, the roots now
        // resolve through the link, so the resolved path counts too.
        $roots = AllowedRoots::resolved();
        $real = realpath($path);
        if (!AllowedRoots::contains($path, $roots) && ($real === false || !AllowedRoots::contains($real, $roots))) {
            return GateResult::refused('outside_allowed');
        }

        // 2. lstat: a symbolic link, or absent / not a directory.
        $st = @lstat($path);
        if ($st !== false && (($st['mode'] & 0170000) === 0120000)) {
            return GateResult::refused('relocated');
        }
        if ($st === false || (($st['mode'] & 0170000) !== 0040000)) {
            return GateResult::missing();
        }

        // 3. A directory above it was replaced by a link.
        if (realpath($path) !== $path) {
            return GateResult::refused('relocated');
        }

        // 4. Not readable.
        if (!self::readable($path)) {
            return GateResult::refused('unreadable');
        }

        return null;
    }

    /** The `is_readable` plus `opendir` gate (mirrors the add's gate). */
    private static function readable(string $path): bool
    {
        if (!is_readable($path)) {
            return false;
        }

        $handle = @opendir($path);
        if ($handle === false) {
            return false;
        }

        closedir($handle);

        return true;
    }
}
