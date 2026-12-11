<?php

namespace Tests\Support;

use ClarionApp\ProjectPortfolio\Models\NodeSetting;
use Illuminate\Support\Facades\DB;

/**
 * Saves node settings the way the node's own row holds them, through the
 * NodeSetting model (its row created first, then one update), for tests
 * that show a reader follows a saved value before any screen can save one.
 *
 * Columns are the table's: allowed_locations (a list, stored as JSON),
 * pull_enabled, pull_interval_minutes, scan_interval_minutes,
 * requests_per_run, requests_per_day. A null value resets that setting.
 */
trait SavesNodeSettings
{
    /** @param array<string, mixed> $columns */
    protected function saveNodeSettings(array $columns, string $nodeId = self::NODE_A): void
    {
        if (array_key_exists('allowed_locations', $columns) && is_array($columns['allowed_locations'])) {
            $columns['allowed_locations'] = json_encode(
                array_values($columns['allowed_locations']),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        }

        NodeSetting::ensureForNode($nodeId);
        $now = now();
        $updated = NodeSetting::query()
            ->where('node_id', $nodeId)
            ->update($columns + ['changed_at' => $now, 'updated_at' => $now]);
        $this->assertSame(1, $updated, 'premise: the node\'s settings row was saved');
    }

    /** Save the allowed locations as exactly $paths (none: a saved empty list). */
    protected function saveAllowedLocations(string ...$paths): void
    {
        $this->saveNodeSettings(['allowed_locations' => $paths]);
    }

    /** The node's settings row as stored (raw), or null when there is none. */
    protected function nodeSettingsRow(string $nodeId = self::NODE_A): ?array
    {
        $row = DB::table('project_portfolio_node_settings')->where('node_id', $nodeId)->first();

        return $row === null ? null : (array) $row;
    }
}
