<?php

namespace ClarionApp\ProjectPortfolio\Http\Resources;

use ClarionApp\ProjectPortfolio\Settings\EffectiveSettings;
use ClarionApp\ProjectPortfolio\Settings\LocationRules;
use ClarionApp\ProjectPortfolio\Settings\NodeSettingRefusal;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Settings\SettingSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The body of GET settings/node and of every node settings change: the six
 * settings in effect, each with its source, the allowed locations with
 * their status on this node now, and when anything was last changed.
 * Building it writes nothing and does not depend on the assistant. No
 * resolved path, link target, owner or mode is ever returned.
 */
final class NodeSettingsResource
{
    /** @return array<string, mixed> exactly the API's keys */
    public static function for(EffectiveSettings $settings): array
    {
        $nodeId = $settings->nodeId;

        return [
            'node_configured'       => $nodeId !== null,
            'setup_sentence'        => $nodeId === null ? NodeSettingRefusal::NodeNotConfigured->message() : null,
            'changed_at'            => $nodeId === null ? null : self::changedAt($nodeId),
            'allowed_locations'     => [
                'source'    => $settings->allowedLocationsSource->value,
                'max'       => LocationRules::MAX_ENTRIES,
                'locations' => array_map(static fn (string $entry): array => [
                    'key'        => LocationRules::key($entry),
                    'path'       => self::shown($entry),
                    'status'     => LocationRules::status($entry),
                    'whole_disk' => LocationRules::wholeDisk($entry),
                ], $settings->allowedLocations),
            ],
            'pull_enabled'          => [
                'value'  => $settings->pullEnabled,
                'source' => $settings->pullEnabledSource->value,
            ],
            'pull_interval_minutes' => self::number($settings->pullIntervalMinutes, $settings->pullIntervalSource, NodeSettings::PULL_INTERVAL_MIN, NodeSettings::INTERVAL_MAX),
            'scan_interval_minutes' => self::number($settings->scanIntervalMinutes, $settings->scanIntervalSource, NodeSettings::SCAN_INTERVAL_MIN, NodeSettings::INTERVAL_MAX),
            'requests_per_run'      => self::number($settings->requestsPerRun, $settings->requestsPerRunSource, 0, NodeSettings::REQUESTS_MAX),
            'requests_per_day'      => self::number($settings->requestsPerDay, $settings->requestsPerDaySource, 0, NodeSettings::REQUESTS_MAX),
        ];
    }

    /**
     * The entry as shown: itself, or, for a configured entry that is not
     * valid UTF-8 (which a JSON body cannot carry), each invalid byte
     * replaced by U+FFFD. Its key stays the key of the entry in effect.
     */
    private static function shown(string $entry): string
    {
        if (mb_check_encoding($entry, 'UTF-8')) {
            return $entry;
        }

        return (string) json_decode(json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true, 2, JSON_THROW_ON_ERROR);
    }

    /** @return array{value: int, source: string, min: int, max: int} */
    private static function number(int $value, SettingSource $source, int $min, int $max): array
    {
        return ['value' => $value, 'source' => $source->value, 'min' => $min, 'max' => $max];
    }

    private static function changedAt(string $nodeId): ?string
    {
        $raw = DB::table('project_portfolio_node_settings')->where('node_id', $nodeId)->value('changed_at');

        return $raw === null ? null : Carbon::parse($raw)->toIso8601ZuluString();
    }
}
