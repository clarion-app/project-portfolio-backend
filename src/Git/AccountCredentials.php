<?php

namespace ClarionApp\ProjectPortfolio\Git;

/**
 * The credential helpers of the account's own global git configuration:
 * exactly the `credential.helper` and `credential.<url>.helper` entries of
 * `<home>/.config/git/config` and then `<home>/.gitconfig` (the order git
 * itself reads them in), includes followed, in config order. Nothing else
 * from those files.
 *
 * Each file is read by its own `git config --file <f> --includes -z
 * --get-regexp`, started by `PullRunner` like every pull process, in a
 * new, empty working directory outside any repository (so neither a
 * repository's own configuration nor an `includeIf "gitdir:…"` can take
 * part), with the replaced environment and no helper pairs.
 * A key or value that is not one plain line is dropped.
 */
final class AccountCredentials
{
    /** @return list<array{0: string, 1: string}> the [key, value] helper pairs, in config order */
    public static function helpers(string $home): array
    {
        $home = rtrim($home, '/');
        if ($home === '') {
            return [];
        }

        $files = array_values(array_filter(
            [$home.'/.config/git/config', $home.'/.gitconfig'],
            static fn (string $file): bool => is_file($file),
        ));
        if ($files === []) {
            return [];
        }

        $cwd = sys_get_temp_dir().'/pp-account-read-'.bin2hex(random_bytes(8));
        if (! @mkdir($cwd, 0700) && ! is_dir($cwd)) {
            return [];
        }

        try {
            $pairs = [];
            foreach ($files as $file) {
                foreach (self::read($file, $home, $cwd) as $pair) {
                    $pairs[] = $pair;
                }
            }

            return $pairs;
        } finally {
            @rmdir($cwd);
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private static function read(string $file, string $home, string $cwd): array
    {
        // A pull process like every other (setsid, timeout, the replaced
        // environment), with no helper pairs of its own and no repository:
        // run in $cwd with git's search stopped at its parent.
        try {
            $result = (new PullRunner(null, [], $home))->run(PullCommand::accountHelpers($file), $cwd, null);
        } catch (GitFailure) {
            return [];
        }

        if ($result['exit'] !== 0 || $result['timed_out']) {
            return []; // 1: no helper; anything else: an unreadable file gives none
        }

        $pairs = [];
        foreach (explode("\0", $result['output']) as $entry) {
            if ($entry === '') {
                continue;
            }
            $newline = strpos($entry, "\n");
            if ($newline === false) {
                continue; // a key without a value
            }
            $key = substr($entry, 0, $newline);
            $value = substr($entry, $newline + 1);
            if (preg_match(PullCommand::HELPER_KEY_PATTERN, $key) !== 1
                || str_contains($key, "\n")
                || str_contains($value, "\n")
                || str_contains($value, "\0")
            ) {
                continue;
            }
            $pairs[] = [$key, $value];
        }

        return $pairs;
    }
}
