<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModel;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModelState;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A run's job takes its one attempt here, in one transaction under the
 * lane lock:
 *
 * 1. only the job the lane is waiting for may claim (same run, run not
 *    ended, the queued token matches), and its token is consumed, so a
 *    repeated or duplicated delivery does nothing;
 * 2. no claim while another attempt is live;
 * 3. the per-run limit, then the daily limit, end the run when reached;
 * 4. the setting must be ready, else the run ends (`no_model`,
 *    `server_gone`);
 * 5. the first eligible project (`DescriptionNeed`) whose owner is not
 *    skipped in this run, else the run ends (`nothing`);
 * 6. the attempt is written on the lane (counted in the run) and on the
 *    location, and the request is counted in the ledger before anything
 *    is sent.
 */
final class DescriptionClaims
{
    public static function claim(string $nodeId, string $runId, string $token, CarbonInterface $now): ?DescriptionClaim
    {
        return DB::transaction(static function () use ($nodeId, $runId, $token, $now): ?DescriptionClaim {
            $lane = DescribeLane::lockForNode($nodeId);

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
            $candidate = DescriptionNeed::firstCandidate(
                $nodeId,
                $now,
                static fn (Project $project): bool => ! in_array((string) $project->user_id, $skipped, true),
            );
            if ($candidate === null) {
                return self::end($lane, AnalysisDispatcher::END_NOTHING, $now);
            }
            [$project, $row] = $candidate;

            $attemptId = (string) Str::uuid();

            $lane->fill([
                'attempt_id'         => $attemptId,
                'attempt_project_id' => (string) $project->id,
                'attempt_started_at' => $now,
                'attempt_until'      => $now->copy()->addSeconds(RequestBound::leaseSeconds()),
                'run_sent'           => (int) $lane->run_sent + 1,
            ]);
            $lane->save();

            ProjectLocation::query()
                ->where('node_id', $nodeId)
                ->where('project_id', (string) $project->id)
                ->update([
                    'describe_attempt_id'   => $attemptId,
                    'describe_attempted_at' => $now,
                ]);

            DescriptionRequest::query()->create([
                'node_id'    => $nodeId,
                'attempt_id' => $attemptId,
                'project_id' => (string) $project->id,
                'user_id'    => (string) $project->user_id,
                'counted_at' => $now,
            ]);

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
