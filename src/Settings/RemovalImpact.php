<?php

namespace ClarionApp\ProjectPortfolio\Settings;

use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;
use Illuminate\Support\Facades\DB;

/**
 * How many of this node's projects only one allowed location allows, asked
 * before it is removed.
 *
 * It counts the live projects held on this node (every user's, paused or
 * not) whose location row on this node lies under the location and under
 * no other entry left in the list in effect. A project counts as under a
 * location the way the path gate judges it: its stored path, or that path
 * resolved, is the location resolved or beneath it. A location that does
 * not resolve counts nothing. Only the number is returned; nothing is
 * written and nothing is locked.
 */
final class RemovalImpact
{
    /**
     * The count for the entry whose key is $key, or why it cannot be asked.
     * Refusals in order: node_not_configured, configured_locations_unsavable,
     * location_not_listed (the order the removal itself answers).
     */
    public static function count(?string $nodeId, string $key): NodeSettingRefusal|int
    {
        if ($nodeId === null) {
            return NodeSettingRefusal::NodeNotConfigured;
        }

        $settings = NodeSettings::current();
        $list = $settings->allowedLocations;

        if ($settings->allowedLocationsSource === SettingSource::Configuration) {
            [$list, $savable] = NodeSettings::configuredLocations();
            if (! $savable) {
                return NodeSettingRefusal::ConfiguredLocationsUnsavable;
            }
        }

        $entry = null;
        $remaining = [];
        foreach ($list as $candidate) {
            if ($entry === null && LocationRules::key($candidate) === $key) {
                $entry = $candidate;
            } else {
                $remaining[] = $candidate;
            }
        }

        if ($entry === null) {
            return NodeSettingRefusal::LocationNotListed;
        }

        $rootThis = self::resolve([$entry]);
        if ($rootThis === []) {
            return 0;
        }

        return self::countOnlyUnder($nodeId, $rootThis, self::resolve($remaining));
    }

    /**
     * @param list<string> $rootThis the location, resolved
     * @param list<string> $rootsAfter the entries left, resolved
     */
    private static function countOnlyUnder(string $nodeId, array $rootThis, array $rootsAfter): int
    {
        $paths = DB::table('project_portfolio_locations as l')
            ->join('project_portfolio_projects as p', static function ($join): void {
                $join->on('p.id', '=', 'l.project_id')->whereNull('p.deleted_at');
            })
            ->where('l.node_id', $nodeId)
            ->where('p.node_id', $nodeId)
            ->orderBy('l.project_id')
            ->select('l.path')
            ->cursor()
            ->map(static fn (object $row): string => (string) $row->path);

        $count = 0;
        foreach ($paths as $path) {
            $real = self::real($path);

            if (self::under($path, $real, $rootThis) && ! self::under($path, $real, $rootsAfter)) {
                $count++;
            }
        }

        return $count;
    }

    /** @param list<string> $roots */
    private static function under(string $path, string|false $real, array $roots): bool
    {
        if ($roots === []) {
            return false;
        }

        return AllowedRoots::contains($path, $roots) || ($real !== false && AllowedRoots::contains($real, $roots));
    }

    /**
     * Each entry resolved, those that do not resolve dropped.
     *
     * @param list<string> $entries
     * @return list<string>
     */
    private static function resolve(array $entries): array
    {
        $roots = [];
        foreach ($entries as $entry) {
            $real = self::real($entry);
            if ($real !== false) {
                $roots[] = $real;
            }
        }

        return $roots;
    }

    /** realpath(), false for a path holding NUL (which realpath() would throw on). */
    private static function real(string $path): string|false
    {
        return str_contains($path, "\0") ? false : @realpath($path);
    }
}
