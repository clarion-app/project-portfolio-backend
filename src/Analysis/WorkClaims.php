<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Describe\DescribeLimits;
use ClarionApp\ProjectPortfolio\Describe\DescriptionClaim;
use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Notes\NoteClaim;
use ClarionApp\ProjectPortfolio\Notes\NoteNeed;
use ClarionApp\ProjectPortfolio\Support\LockConflicts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A run's job takes its one attempt here, a description or a change note,
 * in one transaction under the lane lock:
 *
 * 1. only the job the lane is waiting for may claim (same run, run not
 *    ended, the queued token matches), and its token is consumed, so a
 *    repeated or duplicated delivery does nothing;
 * 2. no claim while another attempt, of either kind, is live;
 * 3. the per-run limit, then the daily limit (both kinds counted
 *    together), end the run when reached;
 * 4. the setting must be ready, else the run ends (`no_model`,
 *    `server_gone`);
 * 5. the first piece of work in the queue's order (`WorkQueue`) whose
 *    owner is not skipped in this run, else the run ends (`nothing`);
 * 6. the attempt is written on the lane (with its kind, counted in the
 *    run) and on the location, and the request is counted in the ledger
 *    (with its kind) before anything is sent.
 *
 * A note claim also carries the starting point as it is now (fingerprint
 * and time) and the latest note's `written_at`, read under the lock.
 *
 * The location row is marked after the counts and candidates were read,
 * without a lock of its own; a check that saves that row in between makes
 * MariaDB refuse the mark (1020). The engine has then rolled the whole
 * claim back, token included, so it is run again with fresh reads
 * (`LockConflicts::retry()`) rather than leaving the run's link unclaimed
 * until it counts as lost.
 *
 * The mark also requires that no pull holds the row (`pull_until` free).
 * When a pull took it after the candidate read, the mark changes no row
 * (or, on MariaDB, raises the 1020 above): `CandidateTaken` rolls the
 * claim back and it is run again, and the candidate queries no longer
 * offer that project. After ROUNDS such rounds the run ends as `nothing`;
 * the next run starts normally. Nothing is run again inside a caller's
 * transaction.
 */
final class WorkClaims
{
    /** Claims tried again after losing their candidate to a pull, before the run ends. */
    public const ROUNDS = 3;

    public static function claim(string $nodeId, string $runId, string $token, CarbonInterface $now): DescriptionClaim|NoteClaim|null
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            try {
                return LockConflicts::retry(static fn (): DescriptionClaim|NoteClaim|null => self::attempt($nodeId, $runId, $token, $now));
            } catch (CandidateTaken $e) {
                if (DB::transactionLevel() > 0) {
                    throw $e;
                }
            }
        }

        return LockConflicts::retry(static fn (): null => self::endWithNothing($nodeId, $runId, $token, $now));
    }

    /**
     * Every round lost its candidate to a pull: the job the lane waits for
     * consumes its token and ends the run as `nothing`.
     */
    private static function endWithNothing(string $nodeId, string $runId, string $token, CarbonInterface $now): null
    {
        return DescribeLane::decide($nodeId, static function (DescribeLane $lane) use ($runId, $token, $now): null {
            if ($lane->run_id !== $runId || $lane->run_ended_at !== null || $lane->queued_token === null
                || $lane->queued_token !== $token) {
                return null;
            }

            $lane->queued_token = null;
            $lane->queued_at = null;

            return self::end($lane, AnalysisDispatcher::END_NOTHING, $now);
        });
    }

    private static function attempt(string $nodeId, string $runId, string $token, CarbonInterface $now): DescriptionClaim|NoteClaim|null
    {
        return DescribeLane::decide($nodeId, static function (DescribeLane $lane) use ($nodeId, $runId, $token, $now): DescriptionClaim|NoteClaim|null {

            if ($lane->run_id !== $runId || $lane->run_ended_at !== null || $lane->queued_token === null
                || $lane->queued_token !== $token) {
                return null;
            }

            $lane->queued_token = null;
            $lane->queued_at = null;

            if ($lane->attemptLive($now)) {
                $lane->save();

                return null;
            }

            if ((int) $lane->run_sent >= (int) $lane->run_budget) {
                return self::end($lane, AnalysisDispatcher::END_PER_RUN_LIMIT, $now);
            }

            if (DescriptionRequest::countedInLastDay($nodeId, $now) >= DescribeLimits::daily()) {
                return self::end($lane, AnalysisDispatcher::END_DAILY_LIMIT, $now);
            }

            $setting = app(AnalysisModel::class)->current($nodeId);
            if (! $setting->isReady()) {
                return self::end(
                    $lane,
                    $setting->kind === AnalysisModelState::SERVER_GONE
                        ? AnalysisDispatcher::END_SERVER_GONE
                        : AnalysisDispatcher::END_NO_MODEL,
                    $now,
                );
            }

            $skipped = $lane->skippedOwners();
            $candidate = WorkQueue::firstCandidate(
                $nodeId,
                $now,
                static fn (Project $project): bool => ! in_array((string) $project->user_id, $skipped, true),
            );
            if ($candidate === null) {
                return self::end($lane, AnalysisDispatcher::END_NOTHING, $now);
            }
            ['kind' => $kind, 'project' => $project, 'row' => $row] = $candidate;
            $isNote = $kind === WorkQueue::NOTE;

            $attemptId = (string) Str::uuid();

            $lane->fill([
                'attempt_id'         => $attemptId,
                'attempt_project_id' => (string) $project->id,
                'attempt_work'       => $kind,
                'attempt_started_at' => $now,
                'attempt_until'      => $now->copy()->addSeconds(RequestBound::leaseSeconds()),
                'run_sent'           => (int) $lane->run_sent + 1,
            ]);
            $lane->save();

            $marked = ProjectLocation::query()
                ->where('node_id', $nodeId)
                ->where('project_id', (string) $project->id)
                ->where(static fn ($q) => $q->whereNull('pull_until')->orWhere('pull_until', '<', $now))
                ->update($isNote
                    ? ['note_attempt_id' => $attemptId, 'note_attempted_at' => $now]
                    : ['describe_attempt_id' => $attemptId, 'describe_attempted_at' => $now]);
            if ($marked === 0) {
                throw new CandidateTaken();
            }

            DescriptionRequest::query()->create([
                'node_id'    => $nodeId,
                'attempt_id' => $attemptId,
                'project_id' => (string) $project->id,
                'user_id'    => (string) $project->user_id,
                'work'       => $kind,
                'counted_at' => $now,
            ]);

            if ($isNote) {
                return new NoteClaim(
                    nodeId: $nodeId,
                    runId: $runId,
                    attemptId: $attemptId,
                    projectId: (string) $project->id,
                    ownerId: (string) $project->user_id,
                    serverId: (string) $setting->serverId,
                    model: (string) $setting->model,
                    baseFingerprint: (string) $row->note_base_fingerprint,
                    baseAt: $row->note_base_at,
                    latestNoteAt: NoteNeed::latestWrittenAt((string) $project->id),
                );
            }

            return new DescriptionClaim(
                nodeId: $nodeId,
                runId: $runId,
                attemptId: $attemptId,
                projectId: (string) $project->id,
                ownerId: (string) $project->user_id,
                serverId: (string) $setting->serverId,
                model: (string) $setting->model,
                descriptionAtAtClaim: $project->description_at,
            );
        });
    }

    private static function end(DescribeLane $lane, string $reason, CarbonInterface $now): null
    {
        $lane->endRun($reason, $now);
        $lane->save();

        return null;
    }
}
