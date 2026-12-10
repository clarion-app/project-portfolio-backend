<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Jobs\PullProjectJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only place a `PullProjectJob` is queued. Each queue is one
 * conditional UPDATE that sets the row's one token; only when it changed
 * the row is the job dispatched, so a project never has two pull jobs.
 * Pull jobs go to the node's default queue, like checks, descriptions and
 * notes.
 */
final class PullDispatcher
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const OFF = 'off';

    private const TABLE = 'project_portfolio_locations';

    /** Queue a pull of a due project (the sweep). True when it was queued. */
    public static function queue(string $nodeId, string $projectId): bool
    {
        $now = now();
        $token = (string) Str::uuid();

        $affected = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->whereNull('pull_queued_token')
            ->where(static fn ($q) => $q->whereNull('pull_until')->orWhere('pull_until', '<', $now))
            ->update([
                'pull_queued_token' => $token,
                'pull_queued_at'    => $now,
            ]);

        if ($affected === 0) {
            return false;
        }

        PullProjectJob::dispatch($nodeId, $projectId, $token);

        return true;
    }

    /**
     * Pull now: one conditional UPDATE sets the request, the token and the
     * queued time together, with no read before it. `queued` when it
     * queued the job; otherwise a plain re-read tells `off` (the project's
     * switch is off) from `running` (a pull is already queued or running:
     * still one pull).
     */
    public static function requestNow(string $nodeId, string $projectId): string
    {
        $now = now();
        $token = (string) Str::uuid();

        $affected = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where('pull_enabled', true)
            ->whereNull('pull_queued_token')
            ->where(static fn ($q) => $q->whereNull('pull_until')->orWhere('pull_until', '<', $now))
            ->update([
                'pull_requested_at' => $now,
                'pull_queued_token' => $token,
                'pull_queued_at'    => $now,
            ]);

        if ($affected > 0) {
            PullProjectJob::dispatch($nodeId, $projectId, $token);

            return self::QUEUED;
        }

        $enabled = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->value('pull_enabled');

        return $enabled !== null && ! (bool) $enabled ? self::OFF : self::RUNNING;
    }
}
