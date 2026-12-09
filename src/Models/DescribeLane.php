<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The node's describe run lane: one row per node, keyed by node_id. Every
 * description decision on the node takes this row's lock first
 * (`decide()`). Never bridged.
 */
class DescribeLane extends Model
{
    protected $table = 'project_portfolio_describe_lanes';

    protected $primaryKey = 'node_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    /**
     * Run $decision in a transaction that holds the node's lane lock, with
     * the locked lane. Every description decision on the node goes through
     * here, so they run one after another.
     *
     * The lane row is created first, if absent, in a statement of its own
     * outside the deciding transaction. Inside it the row is only ever
     * locked with `select … for update`: an insert-or-ignore there would
     * take a shared lock on the existing row and keep it until commit, and
     * two decisions that each hold that shared lock and wait for the
     * exclusive one deadlock on MariaDB.
     *
     * @template T
     *
     * @param  Closure(self): T  $decision
     * @return T
     */
    public static function decide(string $nodeId, Closure $decision): mixed
    {
        self::ensureForNode($nodeId);

        return DB::transaction(static fn () => $decision(
            static::query()->where('node_id', $nodeId)->lockForUpdate()->firstOrFail()
        ));
    }

    /** Create the node's lane if it does not exist yet (lanes are never deleted). */
    private static function ensureForNode(string $nodeId): void
    {
        if (static::query()->where('node_id', $nodeId)->exists()) {
            return;
        }

        $now = now();
        static::query()->insertOrIgnore([
            'node_id'    => $nodeId,
            'run_budget' => 0,
            'run_sent'   => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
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
        $this->attempt_work = null;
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
