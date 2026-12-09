<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The node's describe run lane: one row per node, keyed by node_id. Every
 * description decision on the node takes this row's lock first. Never
 * bridged.
 */
class DescribeLane extends Model
{
    protected $table = 'project_portfolio_describe_lanes';

    protected $primaryKey = 'node_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'run_budget'         => 'integer',
            'run_sent'           => 'integer',
            'run_skip_users'     => 'array',
            'run_started_at'     => 'datetime',
            'run_ended_at'       => 'datetime',
            'backoff_until'      => 'datetime',
            'queued_at'          => 'datetime',
            'attempt_started_at' => 'datetime',
            'attempt_until'      => 'datetime',
        ];
    }
}
