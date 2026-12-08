<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * DM (U3): allowed_roots is a colon-separated list of directories, each
 * resolved with realpath (which leaves no trailing slash; the root
 * directory stays /). Non-existent and relative entries are ignored.
 * contains() is true for a path equal to, or beneath, a root — including
 * through a symlinked root — and false for a sibling that merely shares a
 * prefix. An entry of / allows the whole disk.
 */
final class AllowedRoots
{
    /** @return list<string> the resolved roots, in order */
    public static function resolved(): array
    {
        $raw = (string) config('project-portfolio.allowed_roots', '');

        if ($raw === '') {
            return [];
        }

        $roots = [];
        foreach (explode(':', $raw) as $entry) {
            $entry = trim($entry);

            if ($entry === '' || $entry[0] !== '/') {
                continue; // empty or relative
            }

            $real = realpath($entry);

            if ($real === false) {
                continue; // non-existent
            }

            $roots[] = $real;
        }

        return $roots;
    }

    public static function contains(string $realPath): bool
    {
        foreach (self::resolved() as $root) {
            if ($realPath === $root || $root === '/' || str_starts_with($realPath, $root . '/')) {
                return true;
            }
        }

        return false;
    }
}
