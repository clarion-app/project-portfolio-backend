<?php

namespace ClarionApp\ProjectPortfolio\Settings;

use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The one resolver of the six node settings, and the only reader of their
 * configuration keys outside the provider's boot guard.
 *
 * Per setting: a saved value that passes its read rule is in effect
 * (source settings); otherwise the configuration value, read exactly as
 * before the settings table existed, or the built-in default (source
 * configuration). A saved value failing its read rule (changed outside
 * Clarion) is ignored as a whole and the row is not rewritten.
 *
 * Nothing is cached: current() reads the row again on every call, so a
 * long-running worker or sweep sees a save at its next read. forRequest()
 * keeps one snapshot on the request's own attributes, for that request
 * only. The row is read with the query builder (no model casts), so a
 * saved value is checked as stored.
 */
final class NodeSettings
{
    private const TABLE = 'project_portfolio_node_settings';

    private const ATTRIBUTE = 'project-portfolio.node-settings';

    public const PULL_INTERVAL_MIN = 60;

    public const INTERVAL_MAX = 525600;

    public const SCAN_INTERVAL_MIN = 1;

    public const REQUESTS_MAX = 1000000;

    public static function current(): EffectiveSettings
    {
        $nodeId = NodeIdentity::current();
        $configured = self::fromConfiguration($nodeId);

        if ($nodeId === null) {
            return $configured;
        }

        $row = DB::table(self::TABLE)->where('node_id', $nodeId)->first();

        if ($row === null) {
            return $configured;
        }

        $locations = self::savedLocations($row->allowed_locations ?? null);
        $pullEnabled = self::savedFlag($row->pull_enabled ?? null);
        $pullInterval = self::savedInt($row->pull_interval_minutes ?? null, self::PULL_INTERVAL_MIN, self::INTERVAL_MAX);
        $scanInterval = self::savedInt($row->scan_interval_minutes ?? null, self::SCAN_INTERVAL_MIN, self::INTERVAL_MAX);
        $perRun = self::savedInt($row->requests_per_run ?? null, 0, self::REQUESTS_MAX);
        $perDay = self::savedInt($row->requests_per_day ?? null, 0, self::REQUESTS_MAX);

        return new EffectiveSettings(
            nodeId: $nodeId,
            allowedLocations: $locations ?? $configured->allowedLocations,
            allowedLocationsSource: self::source($locations),
            pullEnabled: $pullEnabled ?? $configured->pullEnabled,
            pullEnabledSource: self::source($pullEnabled),
            pullIntervalMinutes: $pullInterval ?? $configured->pullIntervalMinutes,
            pullIntervalSource: self::source($pullInterval),
            scanIntervalMinutes: $scanInterval ?? $configured->scanIntervalMinutes,
            scanIntervalSource: self::source($scanInterval),
            requestsPerRun: $perRun ?? $configured->requestsPerRun,
            requestsPerRunSource: self::source($perRun),
            requestsPerDay: $perDay ?? $configured->requestsPerDay,
            requestsPerDaySource: self::source($perDay),
        );
    }

    /** One snapshot for the lifetime of one request (a list of N projects costs one read). */
    public static function forRequest(Request $request): EffectiveSettings
    {
        $snapshot = $request->attributes->get(self::ATTRIBUTE);
        if ($snapshot instanceof EffectiveSettings) {
            return $snapshot;
        }

        $snapshot = self::current();
        $request->attributes->set(self::ATTRIBUTE, $snapshot);

        return $snapshot;
    }

    /** The values from configuration alone (or the built-in defaults), ignoring anything saved. */
    public static function configured(): EffectiveSettings
    {
        return self::fromConfiguration(NodeIdentity::current());
    }

    /**
     * The configured allowed locations and whether all of them could be
     * saved (the start of a first change from configuration).
     *
     * @return array{0: list<string>, 1: bool}
     */
    public static function configuredLocations(): array
    {
        return LocationRules::fromConfiguration((string) config('project-portfolio.allowed_roots', ''));
    }

    private static function fromConfiguration(?string $nodeId): EffectiveSettings
    {
        $c = SettingSource::Configuration;

        [$locations] = self::configuredLocations();

        return new EffectiveSettings(
            nodeId: $nodeId,
            allowedLocations: $locations,
            allowedLocationsSource: $c,
            pullEnabled: self::configuredFlag(config('project-portfolio.pull_enabled', true)),
            pullEnabledSource: $c,
            pullIntervalMinutes: self::configuredPullInterval(config('project-portfolio.pull_interval_minutes', 60)),
            pullIntervalSource: $c,
            scanIntervalMinutes: (int) config('project-portfolio.scan_interval_minutes', 15),
            scanIntervalSource: $c,
            requestsPerRun: max(0, (int) config('project-portfolio.describe_per_run_limit', 20)),
            requestsPerRunSource: $c,
            requestsPerDay: max(0, (int) config('project-portfolio.describe_daily_limit', 200)),
            requestsPerDaySource: $c,
        );
    }

    /** Off only for a false-like value (false, "false", 0, "0", "off", "no", any case); anything else, null included, is on. */
    private static function configuredFlag(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false;
    }

    /** A whole number, never below the 60-minute floor; anything else is 60. */
    private static function configuredPullInterval(mixed $value): int
    {
        $minutes = filter_var($value, FILTER_VALIDATE_INT);

        return max(self::PULL_INTERVAL_MIN, $minutes === false ? self::PULL_INTERVAL_MIN : (int) $minutes);
    }

    private static function source(mixed $saved): SettingSource
    {
        return $saved === null ? SettingSource::Configuration : SettingSource::Settings;
    }

    /** The saved switch when it is exactly 0 or 1, else null (not saved, or failing its read rule). */
    private static function savedFlag(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        return match (self::wholeNumber($raw)) {
            0 => false,
            1 => true,
            default => null,
        };
    }

    /** The saved number when it is a whole number within [min, max], else null. */
    private static function savedInt(mixed $raw, int $min, int $max): ?int
    {
        $value = self::wholeNumber($raw);

        if ($value === null || $value < $min || $value > $max) {
            return null;
        }

        return $value;
    }

    /** An integer, or a string of an optional minus and digits (some drivers answer strings), else null. */
    private static function wholeNumber(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/^-?[0-9]{1,10}$/', $raw) === 1) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * The saved list when it is a JSON list of at most 100 distinct
     * strings, each passing the stored-form rule, else null.
     *
     * @return list<string>|null
     */
    public static function savedLocations(mixed $raw): ?array
    {
        if (! is_string($raw)) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! array_is_list($decoded) || count($decoded) > LocationRules::MAX_ENTRIES) {
            return null;
        }

        $seen = [];
        foreach ($decoded as $entry) {
            if (! is_string($entry) || ! LocationRules::storedFormValid($entry) || isset($seen[$entry])) {
                return null;
            }
            $seen[$entry] = true;
        }

        return $decoded;
    }
}
