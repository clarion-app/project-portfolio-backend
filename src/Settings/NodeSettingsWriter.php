<?php

namespace ClarionApp\ProjectPortfolio\Settings;

use ClarionApp\ProjectPortfolio\Models\NodeSetting;
use ClarionApp\ProjectPortfolio\Support\LockConflicts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of this node's settings row. It never touches a project,
 * a location row, the lane, the ledger or any queue, and the row is never
 * bridged.
 *
 * The row is created first, in its own statement outside any transaction
 * (NodeSetting::ensureForNode()). A scalar save or a reset is then one
 * single-column UPDATE; a change to the list locks only
 * that row with SELECT … FOR UPDATE as the first read of its transaction,
 * so two changes made at nearly the same time apply one after the other
 * and the second starts from the first's list.
 */
final class NodeSettingsWriter
{
    private const TABLE = 'project_portfolio_node_settings';

    /** setting => [refusal, min, max] (min and max unused for the switch). */
    private const SCALARS = [
        'pull_enabled'          => [NodeSettingRefusal::PullEnabledInvalid, 0, 1],
        'pull_interval_minutes' => [NodeSettingRefusal::PullIntervalInvalid, NodeSettings::PULL_INTERVAL_MIN, NodeSettings::INTERVAL_MAX],
        'scan_interval_minutes' => [NodeSettingRefusal::ScanIntervalInvalid, NodeSettings::SCAN_INTERVAL_MIN, NodeSettings::INTERVAL_MAX],
        'requests_per_run'      => [NodeSettingRefusal::RequestsPerRunInvalid, 0, NodeSettings::REQUESTS_MAX],
        'requests_per_day'      => [NodeSettingRefusal::RequestsPerDayInvalid, 0, NodeSettings::REQUESTS_MAX],
    ];

    /**
     * Add one allowed location to the list in effect, or answer why not.
     * Refusals in order: node_not_configured, location_invalid,
     * configured_locations_unsavable, location_listed, too_many_locations,
     * confirm_whole_disk. A refusal writes nothing to the list.
     */
    public function addLocation(?string $nodeId, mixed $path, bool $confirmWholeDisk): ?NodeSettingRefusal
    {
        if ($nodeId === null) {
            return NodeSettingRefusal::NodeNotConfigured;
        }

        $entry = LocationRules::normalise($path);
        if ($entry === null) {
            return NodeSettingRefusal::LocationInvalid;
        }

        NodeSetting::ensureForNode($nodeId);

        return LockConflicts::retry(fn (): ?NodeSettingRefusal => DB::transaction(function () use ($nodeId, $entry, $confirmWholeDisk): ?NodeSettingRefusal {
            $row = DB::table(self::TABLE)->where('node_id', $nodeId)->lockForUpdate()->first();

            [$list, $savable] = self::listInEffect($row?->allowed_locations ?? null);

            if (! $savable) {
                return NodeSettingRefusal::ConfiguredLocationsUnsavable;
            }

            if (in_array($entry, $list, true)) {
                return NodeSettingRefusal::LocationListed;
            }

            if (count($list) >= LocationRules::MAX_ENTRIES) {
                return NodeSettingRefusal::TooManyLocations;
            }

            if (! $confirmWholeDisk && LocationRules::wholeDisk($entry)) {
                return NodeSettingRefusal::ConfirmWholeDisk;
            }

            $list[] = $entry;
            self::writeList($nodeId, $list);

            return null;
        }));
    }

    /**
     * Remove the allowed location whose key is $key from the list in
     * effect, or answer why not. Refusals in order: node_not_configured,
     * configured_locations_unsavable, location_not_listed.
     */
    public function removeLocation(?string $nodeId, string $key): ?NodeSettingRefusal
    {
        if ($nodeId === null) {
            return NodeSettingRefusal::NodeNotConfigured;
        }

        NodeSetting::ensureForNode($nodeId);

        return LockConflicts::retry(fn (): ?NodeSettingRefusal => DB::transaction(function () use ($nodeId, $key): ?NodeSettingRefusal {
            $row = DB::table(self::TABLE)->where('node_id', $nodeId)->lockForUpdate()->first();

            [$list, $savable] = self::listInEffect($row?->allowed_locations ?? null);

            if (! $savable) {
                return NodeSettingRefusal::ConfiguredLocationsUnsavable;
            }

            $remaining = array_values(array_filter($list, static fn (string $entry): bool => LocationRules::key($entry) !== $key));

            if (count($remaining) === count($list)) {
                return NodeSettingRefusal::LocationNotListed;
            }

            self::writeList($nodeId, $remaining);

            return null;
        }));
    }

    /**
     * Save one scalar setting, or answer why not. Refusals in order:
     * node_not_configured, then the setting's own rule. pull_enabled takes
     * a JSON boolean; the four numbers take a JSON integer or a string of
     * ASCII digits, within their bounds. The save is one UPDATE of that
     * column and changed_at, so two saves of different settings both stay.
     */
    public function save(?string $nodeId, string $setting, mixed $value): ?NodeSettingRefusal
    {
        if ($nodeId === null) {
            return NodeSettingRefusal::NodeNotConfigured;
        }

        $rule = self::SCALARS[$setting] ?? null;
        if ($rule === null) {
            throw new \InvalidArgumentException('Not a scalar node setting.');
        }

        [$refusal, $min, $max] = $rule;

        if ($setting === 'pull_enabled') {
            if (! is_bool($value)) {
                return $refusal;
            }
            $stored = $value;
        } else {
            $stored = self::wholeNumber($value);
            if ($stored === null || $stored < $min || $stored > $max) {
                return $refusal;
            }
        }

        NodeSetting::ensureForNode($nodeId);
        self::writeColumn($nodeId, $setting, $stored);

        return null;
    }

    /**
     * Reset one of the six settings to the node's configuration (its column
     * back to NULL). Resetting a setting that is not saved changes only
     * changed_at. The only refusal is node_not_configured.
     */
    public function reset(?string $nodeId, string $setting): ?NodeSettingRefusal
    {
        if ($nodeId === null) {
            return NodeSettingRefusal::NodeNotConfigured;
        }

        if ($setting !== 'allowed_locations' && ! isset(self::SCALARS[$setting])) {
            throw new \InvalidArgumentException('Not a node setting.');
        }

        NodeSetting::ensureForNode($nodeId);
        self::writeColumn($nodeId, $setting, null);

        return null;
    }

    /**
     * A JSON integer, or a string of ASCII digits only, as an int; anything
     * else (a float such as 5.0 or 1e3, a sign, spaces, an empty string,
     * null, a boolean) is null. A digit string too long to be within any
     * bound is null rather than overflowing.
     */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            return null;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            return 0;
        }

        return strlen($digits) > 9 ? null : (int) $digits;
    }

    /** One single-column UPDATE of the node's row (never an upsert). */
    private static function writeColumn(string $nodeId, string $column, mixed $value): void
    {
        $now = Carbon::now();

        DB::table(self::TABLE)->where('node_id', $nodeId)->update([
            $column      => $value,
            'changed_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The list a change starts from: the saved list when it passes its
     * read rule; otherwise (not saved, or saved but failing the rule) the
     * configured list, with whether all of it can be saved.
     *
     * @return array{0: list<string>, 1: bool}
     */
    private static function listInEffect(mixed $saved): array
    {
        $list = NodeSettings::savedLocations($saved);

        return $list !== null ? [$list, true] : NodeSettings::configuredLocations();
    }

    /** @param list<string> $list */
    private static function writeList(string $nodeId, array $list): void
    {
        $now = Carbon::now();

        // Never cut: a cut JSON list would be invalid. Every entry has passed its rule.
        DB::table(self::TABLE)->where('node_id', $nodeId)->update([
            'allowed_locations' => json_encode(array_values($list), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'changed_at'        => $now,
            'updated_at'        => $now,
        ]);
    }
}
