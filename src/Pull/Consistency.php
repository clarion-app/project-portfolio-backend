<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\PullCommand;
use ClarionApp\ProjectPortfolio\Git\PullRunner;

/**
 * Whether a repository is consistent after an update that did not end
 * `pulled` (or while an earlier one is marked interrupted), whatever commit
 * HEAD is at:
 *
 * - no lock file is left: `index.lock` and `HEAD.lock` in the git dir,
 *   `packed-refs.lock` and any `*.lock` under `refs/heads/` in the common
 *   dir (found by walking the directory, so no branch name is needed);
 * - HEAD resolves to a commit;
 * - on every path the update changes (`diff --name-only from to`), the
 *   index and the working file match the current HEAD: none of those paths
 *   is listed by `status` (read without optional locks and filtered here,
 *   so no path list is ever put in a process's arguments).
 *
 * It runs under its own time budget (`pull_consistency_seconds`), after
 * the pull's deadline if need be. A check that cannot be completed is not
 * consistent. It never changes anything.
 */
final class Consistency
{
    /**
     * @param list<array{0: string, 1: string}> $helpers   the account's helper pairs
     * @param list<string>|null                 $overrides the filter overrides (enumerated here when null)
     * @return array{consistent: bool, head: ?string}
     */
    public static function check(string $path, GitRepository $repo, ?string $from, ?string $to, array $helpers, ?array $overrides = null): array
    {
        if (self::lockLeft($repo)) {
            return ['consistent' => false, 'head' => null];
        }

        try {
            $runner = new PullRunner(microtime(true) + PullSettings::consistencySeconds(), $helpers);

            $head = $runner->run(PullCommand::headCommit(), $path, $repo);
            $oid = trim($head['output']);
            if ($head['exit'] !== 0 || preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $oid) !== 1) {
                return ['consistent' => false, 'head' => null];
            }

            if (! self::isOid($from) || ! self::isOid($to)) {
                return ['consistent' => true, 'head' => $oid];
            }

            $names = $runner->run(PullCommand::changedNames($from, $to), $path, $repo);
            if ($names['exit'] !== 0 || $names['timed_out']) {
                return ['consistent' => false, 'head' => $oid];
            }
            $paths = array_values(array_filter(explode("\0", $names['output']), static fn (string $p): bool => $p !== ''));
            if ($paths === []) {
                return ['consistent' => true, 'head' => $oid];
            }

            $overrides ??= $runner->filterOverrides($path, $repo);
            $status = $runner->run(PullCommand::status(), $path, $repo, $overrides);
            if ($status['exit'] !== 0 || $status['timed_out']) {
                return ['consistent' => false, 'head' => $oid];
            }

            $changed = array_flip(StatusEntries::paths($status['output']));
            foreach ($paths as $p) {
                if (isset($changed[$p])) {
                    return ['consistent' => false, 'head' => $oid];
                }
            }

            return ['consistent' => true, 'head' => $oid];
        } catch (\Throwable) {
            return ['consistent' => false, 'head' => null];
        }
    }

    /** Whether git (or another program) left a lock the update could have taken. */
    public static function lockLeft(GitRepository $repo): bool
    {
        foreach ([$repo->gitDir.'/index.lock', $repo->gitDir.'/HEAD.lock', $repo->commonDir.'/HEAD.lock', $repo->commonDir.'/packed-refs.lock'] as $lock) {
            if (file_exists($lock) || is_link($lock)) {
                return true;
            }
        }

        $heads = $repo->commonDir.'/refs/heads';
        if (! is_dir($heads)) {
            return false;
        }

        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($heads, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if (str_ends_with($file->getFilename(), '.lock')) {
                    return true;
                }
            }
        } catch (\UnexpectedValueException) {
            // A directory that cannot be read: the state cannot be confirmed.
            return true;
        }

        return false;
    }

    private static function isOid(?string $oid): bool
    {
        return is_string($oid) && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $oid) === 1;
    }
}
