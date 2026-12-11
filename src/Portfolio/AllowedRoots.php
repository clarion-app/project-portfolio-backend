<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Settings\EffectiveSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;

/**
 * DM (U3): the allowed locations in effect (saved on the Settings screen,
 * else PROJECT_PORTFOLIO_ALLOWED_ROOTS), each resolved with realpath
 * (which leaves no trailing slash; the root directory stays /).
 * Non-existent and relative entries are ignored. contains() is true for a
 * path equal to, or beneath, a root — including through a symlinked
 * root — and false for a sibling that merely shares a prefix. An entry of
 * / allows the whole disk.
 *
 * Each call without a snapshot or a resolved list reads the node's
 * settings afresh; callers checking several paths resolve once and pass
 * the list.
 */
final class AllowedRoots
{
    /** @return list<string> the resolved roots, in order */
    public static function resolved(?EffectiveSettings $settings = null): array
    {
        $roots = [];
        foreach (($settings ?? NodeSettings::current())->allowedLocations as $entry) {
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

    /** @param list<string>|null $roots a list from resolved(); null resolves the roots in effect now */
    public static function contains(string $realPath, ?array $roots = null): bool
    {
        foreach ($roots ?? self::resolved() as $root) {
            if ($realPath === $root || $root === '/' || str_starts_with($realPath, $root . '/')) {
                return true;
            }
        }

        return false;
    }
}
