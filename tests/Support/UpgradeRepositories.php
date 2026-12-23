<?php

namespace Tests\Support;

use InvalidArgumentException;
use Symfony\Component\Process\Process;

/**
 * Builds the directories and git repositories an upgrade fixture's rows
 * point at, from a recipe the fixture records, at the fixed root the fixture
 * records. The rows keep the paths (and the location keys and path hashes
 * derived from them) exactly as they were stored, so a test reading the
 * fixture rebuilds the same tree at the same place instead of rewriting any
 * stored value.
 *
 * A recipe is a list of steps, each a list:
 *
 * - `['dir', <relative path>]`: the directory, with its parents.
 * - `['file', <relative path>, <content>]`: the file written, then its
 *   modification time set to FILE_MTIME, so a plain listing reads the same
 *   on every build.
 * - `['git', <relative working directory>, [<argument>, ...]]`: the real git
 *   binary run there with a fixed author and committer (name, e-mail and
 *   date) and the user's and system's configuration ignored, so commits get
 *   the same ids on every build. `{root}` in an argument is the root.
 *
 * Nothing outside the root is written.
 */
final class UpgradeRepositories
{
    /** Every file's modification time (2026-01-01T00:00:00Z). */
    public const FILE_MTIME = 1767225600;

    /** The fixed identity and date every commit is made with. */
    public const IDENTITY = [
        'GIT_AUTHOR_NAME'     => 'Fixture Author',
        'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
        'GIT_COMMITTER_NAME'  => 'Fixture Author',
        'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
        'GIT_AUTHOR_DATE'     => '2026-01-01T00:00:00Z',
        'GIT_COMMITTER_DATE'  => '2026-01-01T00:00:00Z',
    ];

    /**
     * Builds $recipe under $root, which is removed first if it is there.
     *
     * @param list<list<mixed>> $recipe
     */
    public static function build(string $root, array $recipe): void
    {
        self::remove($root);
        mkdir($root, 0700, true);

        self::apply($root, $recipe);
    }

    /**
     * Runs $steps under $root as it is now (a later part of a recipe whose
     * earlier part build() ran).
     *
     * @param list<list<mixed>> $steps
     */
    public static function apply(string $root, array $steps): void
    {
        foreach ($steps as $i => $step) {
            match ($step[0] ?? null) {
                'dir'  => self::dir($root, (string) $step[1]),
                'file' => self::file($root, (string) $step[1], (string) $step[2]),
                'git'  => self::git($root, (string) $step[1], $step[2]),
                default => throw new InvalidArgumentException("recipe step {$i} is not a dir, file or git step"),
            };
        }
    }

    /** Removes $root and everything under it, if it is there. */
    public static function remove(string $root): void
    {
        if ($root === '' || $root === '/' || ! file_exists($root)) {
            return;
        }

        (new Process(['rm', '-rf', $root]))->mustRun();
    }

    /** The output of git $args run in $root/$relative under the fixed identity. */
    public static function git(string $root, string $relative, array $args): string
    {
        $args = array_map(static fn ($arg): string => str_replace('{root}', $root, (string) $arg), $args);
        $process = new Process(array_merge(['git'], $args), self::path($root, $relative), self::IDENTITY + [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
        ]);
        $process->setTimeout(120);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private static function dir(string $root, string $relative): void
    {
        $path = self::path($root, $relative);
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }
    }

    private static function file(string $root, string $relative, string $content): void
    {
        $path = self::path($root, $relative);
        self::dir($root, dirname($relative));
        file_put_contents($path, $content);
        touch($path, self::FILE_MTIME);
    }

    private static function path(string $root, string $relative): string
    {
        if (str_contains('/'.$relative.'/', '/../')) {
            throw new InvalidArgumentException("recipe path {$relative} leaves the root");
        }

        return $relative === '' || $relative === '.' ? $root : $root.'/'.$relative;
    }
}
