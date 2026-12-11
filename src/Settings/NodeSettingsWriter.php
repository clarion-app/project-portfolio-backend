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
 * (NodeSetting::ensureForNode()); a change to the list then locks only
 * that row with SELECT … FOR UPDATE as the first read of its transaction,
 * so two changes made at nearly the same time apply one after the other
 * and the second starts from the first's list.
 */
final class NodeSettingsWriter
{
    private const TABLE = 'project_portfolio_node_settings';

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
