<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * "Unchanged", byte for byte, for a repository a pull refused or failed on.
 *
 * Built on DirectorySnapshot (every entry of the whole directory, `.git`
 * included: type, size, times, the SHA-256 of every file, link targets),
 * plus the permission bits of every entry and of the directory itself.
 *
 * - assertUnchanged($before): nothing at all differs.
 * - assertUnchangedBeyondFetch($before, $remote, $branch): the only
 *   differences are what a fetch of one branch into its one tracking ref
 *   writes: anything under `.git/objects/`, the tracking ref file
 *   `refs/remotes/<remote>/<branch>` (or its one line in `packed-refs`),
 *   its reflog, `.git/shallow` (a shallow clone's fetch bookkeeping), and
 *   the metadata of the directories that hold them. Anything else,
 *   `FETCH_HEAD` and `refs/remotes/<remote>/HEAD` included, fails.
 */
final class PullSnapshot
{
    /**
     * @param array<string, int> $modes      path => permission bits
     * @param list<string>       $packedRefs the lines of `.git/packed-refs`
     */
    private function __construct(
        public readonly string $dir,
        public readonly DirectorySnapshot $tree,
        private array $modes,
        private array $packedRefs,
    ) {}

    public static function take(string $dir): self
    {
        $dir = rtrim($dir, '/');
        $tree = new DirectorySnapshot($dir);

        $modes = ['' => self::mode($dir)];
        foreach (array_keys($tree->entries()) as $path) {
            $modes[$path] = self::mode($dir.'/'.$path);
        }

        return new self($dir, $tree, $modes, self::packedRefsLines($dir));
    }

    public static function assertUnchanged(self $before, string $message = ''): void
    {
        $differences = self::differences($before, self::take($before->dir));

        Assert::assertSame([], $differences, self::prefix($message).'the repository is unchanged, byte for byte and mode for mode');
    }

    public static function assertUnchangedBeyondFetch(self $before, string $remote, string $branch, string $message = ''): void
    {
        Assert::assertSame(
            [],
            self::beyondFetch($before, $remote, $branch),
            self::prefix($message)."nothing but the fetch of {$remote}/{$branch} changed the repository",
        );
    }

    /**
     * The differences between $before and now that a fetch of $branch from
     * $remote does not explain.
     *
     * @return list<string>
     */
    public static function beyondFetch(self $before, string $remote, string $branch): array
    {
        $after = self::take($before->dir);
        $tracking = '.git/refs/remotes/'.$remote.'/'.$branch;
        $reflog = '.git/logs/refs/remotes/'.$remote.'/'.$branch;

        // The directories holding what the fetch may write: their own
        // metadata (times, size) may change, their entries are checked one
        // by one.
        $holders = ['.git', '.git/objects'];
        foreach ([$tracking, $reflog] as $file) {
            for ($parent = dirname($file); $parent !== '.git' && $parent !== '.'; $parent = dirname($parent)) {
                $holders[] = $parent;
            }
        }

        $left = [];
        foreach (self::differences($before, $after) as $line) {
            $path = self::pathOf($line);
            if ($path === '.git/objects' || str_starts_with($path, '.git/objects/')) {
                continue;
            }
            if ($path === $tracking || $path === $reflog || $path === '.git/shallow') {
                continue;
            }
            if (in_array($path, $holders, true) && !str_contains($line, ' type ') && !str_starts_with($line, 'removed: ')) {
                // A holder directory added by the fetch, or its times or
                // size changed: never its type, never removed.
                continue;
            }
            if ($path === '.git/packed-refs' && !str_contains($line, ' type ')
                && self::packedRefsOutside($before, $after, 'refs/remotes/'.$remote.'/'.$branch) === []) {
                continue;
            }
            $left[] = $line;
        }

        return $left;
    }

    /**
     * Every difference, one readable line each: DirectorySnapshot's lines,
     * plus "mode: <path> <old> -> <new>" for a permission change.
     *
     * @return list<string>
     */
    public static function differences(self $before, self $after): array
    {
        // DirectorySnapshot::diff() reads "removed" from the receiver's
        // point of view; call it on $after so an entry present only before
        // is "removed" and one present only after is "added".
        $lines = $after->tree->diff($before->tree);
        foreach ($before->modes as $path => $mode) {
            if (isset($after->modes[$path]) && $after->modes[$path] !== $mode) {
                $lines[] = sprintf('mode: %s %o -> %o', $path === '' ? '.' : $path, $mode, $after->modes[$path]);
            }
        }
        sort($lines);

        return $lines;
    }

    /** @return list<string> packed-refs lines (either side) that differ, other than $ref's */
    private static function packedRefsOutside(self $before, self $after, string $ref): array
    {
        $others = static fn (array $lines): array => array_values(array_filter(
            $lines,
            static fn (string $l): bool => !str_ends_with($l, ' '.$ref),
        ));
        $was = $others($before->packedRefs);
        $now = $others($after->packedRefs);

        return array_values(array_merge(array_diff($now, $was), array_diff($was, $now)));
    }

    /** @return list<string> */
    private static function packedRefsLines(string $dir): array
    {
        $text = (string) @file_get_contents($dir.'/.git/packed-refs');

        return array_values(array_filter(explode("\n", $text), static fn (string $l): bool => $l !== ''));
    }

    private static function pathOf(string $line): string
    {
        // "added: p", "removed: p", "changed: p field a -> b", "mode: p a -> b"
        $rest = substr($line, strpos($line, ': ') + 2);
        if (str_starts_with($line, 'added: ') || str_starts_with($line, 'removed: ')) {
            return $rest;
        }

        return (string) preg_replace('/ (type|size|mtime|ctime|sha256|target) .*$| [0-7]+ -> [0-7]+$/', '', $rest);
    }

    private static function mode(string $path): int
    {
        $st = @lstat($path);

        return $st === false ? -1 : ($st['mode'] & 07777);
    }

    private static function prefix(string $message): string
    {
        return $message === '' ? '' : $message.': ';
    }
}
