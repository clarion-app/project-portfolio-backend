<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Carbon\CarbonInterface;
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

    /**
     * The node's lane, created if absent and locked for the rest of the
     * caller's transaction. Every description decision on the node starts
     * here, so they run one after another.
     */
    public static function lockForNode(string $nodeId): self
    {
        $now = now();
        static::query()->insertOrIgnore([
            'node_id'    => $nodeId,
            'run_budget' => 0,
            'run_sent'   => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return static::query()->where('node_id', $nodeId)->lockForUpdate()->firstOrFail();
    }

    /** True while the lane's attempt is within its lease. */
    public function attemptLive(CarbonInterface $now): bool
    {
        return $this->attempt_id !== null
            && $this->attempt_until !== null
            && $this->attempt_until->greaterThan($now);
    }

    /** End the current run with $reason (the run keeps its counts). */
    public function endRun(string $reason, CarbonInterface $now): void
    {
        $this->run_ended_at = $now;
        $this->run_end_reason = $reason;
        $this->queued_token = null;
        $this->queued_at = null;
    }

    /** Clear the lane's attempt. */
    public function clearAttempt(): void
    {
        $this->attempt_id = null;
        $this->attempt_project_id = null;
        $this->attempt_started_at = null;
        $this->attempt_until = null;
    }

    /** @return list<string> the owners skipped in the current run */
    public function skippedOwners(): array
    {
        return array_values(array_map('strval', (array) ($this->run_skip_users ?? [])));
    }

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
