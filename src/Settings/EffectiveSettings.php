<?php

namespace ClarionApp\ProjectPortfolio\Settings;

/**
 * The six node settings in effect, each with its source. Immutable.
 */
final class EffectiveSettings
{
    /** @param list<string> $allowedLocations the entries in effect, unresolved */
    public function __construct(
        public readonly ?string $nodeId,
        public readonly array $allowedLocations,
        public readonly SettingSource $allowedLocationsSource,
        public readonly bool $pullEnabled,
        public readonly SettingSource $pullEnabledSource,
        public readonly int $pullIntervalMinutes,
        public readonly SettingSource $pullIntervalSource,
        public readonly int $scanIntervalMinutes,
        public readonly SettingSource $scanIntervalSource,
        public readonly int $requestsPerRun,
        public readonly SettingSource $requestsPerRunSource,
        public readonly int $requestsPerDay,
        public readonly SettingSource $requestsPerDaySource,
    ) {}
}
