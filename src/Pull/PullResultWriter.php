<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Support\Facades\DB;

/**
 * The pull's writes to its location row. Each is one transaction whose
 * first statement locks the row, fenced on the attempt id: a row that is
 * gone (removed, moved away) or now carries another attempt is left alone
 * and the result is discarded. A result is also discarded, and the lease
 * given back, when the project is no longer held here (`PullGates::
 * heldHere()`, the project read after the row's lock). Never writes the
 * project record, never broadcasts.
 */
final class PullResultWriter
{
    private const TABLE = 'project_portfolio_locations';

    /**
     * Record that the update is about to start: phase `updating` and the
     * commits it moves between. False when the fence fails (then nothing
     * may be run).
     */
    public static function markUpdating(string $nodeId, string $projectId, string $attemptId, string $from, string $to): bool
    {
        return DB::transaction(static function () use ($nodeId, $projectId, $attemptId, $from, $to): bool {
            $row = self::lockedRow($nodeId, $projectId);
            if ($row === null || $row->pull_attempt_id !== $attemptId) {
                return false;
            }

            DB::table(self::TABLE)
                ->where('node_id', $nodeId)
                ->where('project_id', $projectId)
                ->update([
                    'pull_phase'       => 'updating',
                    'pull_update_from' => $from,
                    'pull_update_to'   => $to,
                ]);

            return true;
        });
    }

    /**
     * The update this attempt marked as begun, read from the row: from and
     * to, or null when the row is gone, carries another attempt, or is not
     * in phase `updating`.
     *
     * @return array{from: ?string, to: ?string}|null
     */
    public static function updateBegun(string $nodeId, string $projectId, string $attemptId): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where('pull_attempt_id', $attemptId)
            ->first(['pull_phase', 'pull_update_from', 'pull_update_to']);

        if ($row === null || $row->pull_phase !== 'updating') {
            return null;
        }

        return ['from' => $row->pull_update_from, 'to' => $row->pull_update_to];
    }

    /**
     * Record the attempt's result and end its lease. False when the fence
     * failed (the result is discarded).
     *
     * - The result, its message, its time and (for `pulled`) the commits.
     * - After a successful fetch: ahead, behind, the fetch time.
     * - The remote key whenever the attempt read it; a back-off failure
     *   against a different remote key counts from zero.
     * - The next due time: an interval after the attempt's start; for a
     *   back-off failure 1, 2, 4, … intervals, capped; `busy` and `stopped`
     *   leave the count and the time the claim set.
     * - The check is due now when the branch or the tracking ref moved.
     * - from/to and the interrupted mark only for `interrupted`.
     */
    public static function write(string $nodeId, string $projectId, string $attemptId, PullOutcome $outcome): bool
    {
        return DB::transaction(static function () use ($nodeId, $projectId, $attemptId, $outcome): bool {
            $row = self::lockedRow($nodeId, $projectId);
            if ($row === null || $row->pull_attempt_id !== $attemptId) {
                return false;
            }
            if (! self::stillHeld($nodeId, $projectId, $row)) {
                PullClaims::release($nodeId, $projectId, $attemptId);

                return false;
            }

            $now = now();
            $started = $row->pull_started_at !== null ? Carbon::parse($row->pull_started_at) : $now->copy();
            $code = $outcome->code;

            $update = [
                'pull_result'       => $code,
                'pull_message'      => TextCut::line($outcome->message(), PullReasons::MESSAGE_MAX),
                'pull_result_at'    => $now,
                'pull_commits'      => $code === 'pulled' ? $outcome->commits : null,
                'pull_attempt_id'   => null,
                'pull_until'        => null,
                'pull_phase'        => null,
                'pull_queued_token' => null,
                'pull_queued_at'    => null,
            ];

            if ($outcome->fetched) {
                $update['pull_ahead'] = $outcome->ahead;
                $update['pull_behind'] = $outcome->behind;
                $update['pull_fetched_at'] = $now;
            }
            if ($outcome->remoteKey !== null) {
                $update['pull_remote_key'] = $outcome->remoteKey;
            }

            if ($code === 'busy' || $code === 'stopped') {
                // Not a failure: the count and the claim's due time stay.
            } elseif (PullReasons::backsOff($code)) {
                $failures = (int) $row->pull_failures;
                if ($outcome->remoteKey !== null && $row->pull_remote_key !== $outcome->remoteKey) {
                    $failures = 0;
                }
                $failures++;
                $update['pull_failures'] = $failures;
                $update['pull_next_at'] = self::backOff($started, $failures);
            } else {
                $update['pull_failures'] = 0;
                $update['pull_next_at'] = $started->copy()->addMinutes(PullSettings::intervalMinutes());
            }

            if ($outcome->branchMoved || $outcome->trackingMoved) {
                $update['next_check_at'] = $now;
            }

            if ($code === 'interrupted') {
                $update['pull_interrupted_at'] = $now;
                $update['pull_update_from'] = $outcome->from;
                $update['pull_update_to'] = $outcome->to;
            } else {
                $update['pull_interrupted_at'] = null;
                $update['pull_update_from'] = null;
                $update['pull_update_to'] = null;
            }

            DB::table(self::TABLE)
                ->where('node_id', $nodeId)
                ->where('project_id', $projectId)
                ->update($update);

            return true;
        });
    }

    /** The wait after the $failures-th consecutive failure: interval · 2^(failures−1), capped. */
    private static function backOff(CarbonInterface $started, int $failures): CarbonInterface
    {
        $interval = PullSettings::intervalMinutes();
        $cap = max($interval, PullSettings::backoffCapMinutes());
        $minutes = $interval;
        for ($i = 1; $i < $failures && $minutes < $cap; $i++) {
            $minutes *= 2;
        }

        return $started->copy()->addMinutes(min($minutes, $cap));
    }

    private static function lockedRow(string $nodeId, string $projectId): ?object
    {
        return DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->lockForUpdate()
            ->first(['pull_attempt_id', 'pull_started_at', 'pull_failures', 'pull_remote_key', 'path', 'holder_epoch']);
    }

    /** The project is live and still held here through the locked row (a plain read, after the lock). */
    private static function stillHeld(string $nodeId, string $projectId, object $row): bool
    {
        $project = Project::withTrashed()->where('id', $projectId)->first();
        if ($project === null || $project->trashed()) {
            return false;
        }

        $location = new ProjectLocation();
        $location->setRawAttributes([
            'node_id'      => $nodeId,
            'project_id'   => $projectId,
            'path'         => $row->path,
            'holder_epoch' => $row->holder_epoch,
        ]);

        return PullGates::heldHere($project, $location, $nodeId);
    }
}
