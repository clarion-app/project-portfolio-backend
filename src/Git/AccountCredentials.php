<?php

namespace ClarionApp\ProjectPortfolio\Git;

use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The credential helpers of the account's own global git configuration:
 * exactly the `credential.helper` and `credential.<url>.helper` entries of
 * `<home>/.config/git/config` and then `<home>/.gitconfig` (the order git
 * itself reads them in), includes followed, in config order. Nothing else
 * from those files.
 *
 * Each file is read by its own `git config --file <f> --includes -z
 * --get-regexp` in a new, empty working directory outside any repository
 * (so neither a repository's own configuration nor an `includeIf
 * "gitdir:…"` can take part), with a replaced read-only environment.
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

        $binary = GitRunner::resolveBinary((string) config('project-portfolio.git_binary', 'git'), (string) getenv('PATH'));
        if ($binary === null) {
            return [];
        }

        $cwd = sys_get_temp_dir().'/pp-account-read-'.bin2hex(random_bytes(8));
        if (! @mkdir($cwd, 0700) && ! is_dir($cwd)) {
            return [];
        }

        try {
            $pairs = [];
            foreach ($files as $file) {
                foreach (self::read($binary, $file, $home, $cwd) as $pair) {
                    $pairs[] = $pair;
                }
            }

            return $pairs;
        } finally {
            @rmdir($cwd);
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private static function read(string $binary, string $file, string $home, string $cwd): array
    {
        $command = PullCommand::accountHelpers($file);
        $process = new Process(
            array_merge([$binary, $command->subcommand()], $command->args()),
            $cwd,
            self::environment($home, $cwd),
            '',
            (float) max(1, (int) config('project-portfolio.git_timeout_seconds', 10)),
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException|ProcessSignaledException|ProcessStartFailedException) {
            return [];
        }

        if ($process->getExitCode() !== 0) {
            return []; // 1: no helper; anything else: an unreadable file gives none
        }

        $pairs = [];
        foreach (explode("\0", $process->getOutput()) as $entry) {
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

    /** The read-only environment: nothing inherited, no global or system configuration, no repository above $cwd. */
    private static function environment(string $home, string $cwd): array
    {
        $env = [];
        foreach (PullRunner::inheritedNames() as $name) {
            $env[$name] = false;
        }

        return array_merge($env, [
            'PATH'                    => PullRunner::absolutePath(),
            'HOME'                    => $home,
            'XDG_CONFIG_HOME'         => $home.'/.config',
            'GIT_CONFIG_GLOBAL'       => '/dev/null',
            'GIT_CONFIG_NOSYSTEM'     => '1',
            'GIT_CEILING_DIRECTORIES' => dirname($cwd),
            'GIT_OPTIONAL_LOCKS'      => '0',
            'GIT_TERMINAL_PROMPT'     => '0',
            'GIT_NO_REPLACE_OBJECTS'  => '1',
            'LC_ALL'                  => 'C',
        ]);
    }
}
