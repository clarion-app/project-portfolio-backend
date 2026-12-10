<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The pull's claim on a location row, and its release. Each is one
 * autocommit conditional UPDATE with no read before it, so two claims of
 * one row (two deliveries of a job, a pull and a check, a pull and a
 * model-material read) are decided by the database one after the other.
 */
final class PullClaims
{
    private const TABLE = 'project_portfolio_locations';

    /**
     * Consume $token and take the pull lease. The claim wins only while
     * the token is still this job's, pulling is switched on for the
     * project, no check holds the scan claim, no other pull holds the
     * lease, and no description or note request is reading the project.
     * The next due time becomes the later of its current value and one
     * interval from now: a claim never moves it earlier.
     *
     * Returns the new attempt id, or null when the claim did not win.
     */
    public static function claim(string $nodeId, string $projectId, string $token): ?string
    {
        $now = now();
        $attempt = (string) Str::uuid();
        $next = self::stamp($now->copy()->addMinutes(PullSettings::intervalMinutes()));
        $leaseStart = $now->copy()->subSeconds(RequestBound::leaseSeconds());

        $affected = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where('pull_queued_token', $token)
            ->where('pull_enabled', true)
            ->where(static fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', $now))
            ->where(static fn ($q) => $q->whereNull('pull_until')->orWhere('pull_until', '<', $now))
            ->where(static fn ($q) => $q->whereNull('describe_attempt_id')
                ->orWhereNull('describe_attempted_at')
                ->orWhere('describe_attempted_at', '<=', $leaseStart))
            ->where(static fn ($q) => $q->whereNull('note_attempt_id')
                ->orWhereNull('note_attempted_at')
                ->orWhere('note_attempted_at', '<=', $leaseStart))
            ->update([
                'pull_queued_token' => null,
                'pull_queued_at'    => null,
                'pull_requested_at' => null,
                'pull_attempt_id'   => $attempt,
                'pull_started_at'   => $now,
                'pull_until'        => $now->copy()->addSeconds(PullSettings::claimSeconds()),
                'pull_phase'        => 'checking',
                'pull_next_at'      => DB::raw(
                    "CASE WHEN pull_next_at IS NOT NULL AND pull_next_at > '{$next}' THEN pull_next_at ELSE '{$next}' END"
                ),
            ]);

        return $affected > 0 ? $attempt : null;
    }

    /**
     * After a lost claim: clear the token if it is still $token. True
     * means the project was busy (a check, another pull or a model read
     * held it, or pulling was switched off); a Pull now request stays and
     * the sweep queues the pull again. False means the token was already
     * consumed or cleared: a repeated delivery, which does nothing.
     */
    public static function clearToken(string $nodeId, string $projectId, string $token): bool
    {
        return DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where('pull_queued_token', $token)
            ->update([
                'pull_queued_token' => null,
                'pull_queued_at'    => null,
            ]) > 0;
    }

    /**
     * Give the lease back without a result (the project is no longer held
     * here, or its row is gone). Fenced on the attempt id.
     */
    public static function release(string $nodeId, string $projectId, string $attemptId): void
    {
        DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where('pull_attempt_id', $attemptId)
            ->update([
                'pull_attempt_id' => null,
                'pull_until'      => null,
                'pull_phase'      => null,
            ]);
    }

    /** A time as the database compares it (the format the query builder writes). */
    private static function stamp(\DateTimeInterface $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
