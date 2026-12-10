<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * This node's saved settings: one row per node, keyed by node_id. Never
 * bridged, so each node keeps its own paths and schedules. Each of the six
 * setting columns is NULL until saved (NULL = the node's configuration
 * applies). Rows are never deleted; a reset sets one column back to NULL.
 *
 * allowed_locations stays a raw string: it is decoded and checked by
 * Settings\NodeSettings' read rule, so malformed JSON is ignored there
 * rather than thrown by a cast. Settings\NodeSettings reads the row with
 * the query builder, so the casts below never decide whether a saved value
 * is in effect.
 */
class NodeSetting extends Model
{
    protected $table = 'project_portfolio_node_settings';

    protected $primaryKey = 'node_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'pull_enabled'          => 'boolean',
            'pull_interval_minutes' => 'integer',
            'scan_interval_minutes' => 'integer',
            'requests_per_run'      => 'integer',
            'requests_per_day'      => 'integer',
            'changed_at'            => 'datetime',
        ];
    }

    /**
     * Create the node's all-NULL row if it does not exist yet. An exists()
     * check, then an insertOrIgnore, each its own statement. Never call
     * this inside a transaction: an INSERT IGNORE there takes a shared lock
     * on an existing row, and two such transactions that then lock the row
     * for update deadlock on MariaDB.
     */
    public static function ensureForNode(string $nodeId): void
    {
        if (static::query()->where('node_id', $nodeId)->exists()) {
            return;
        }

        $now = now();
        static::query()->insertOrIgnore([
            'node_id'    => $nodeId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
