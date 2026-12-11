<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use Carbon\CarbonInterface;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records one description attempt, fenced, in one transaction that locks
 * the lane, then the location, then the project:
 *
 * - the lane's attempt must still be this one (else the lease lapsed and
 *   the lane moved on: discard);
 * - the location must still carry this attempt, and the project must be
 *   live (else it was removed, moved away or repointed meanwhile:
 *   discard).
 *
 * Then the outcome is written:
 *
 * - a usable answer becomes the description (text, time, model and the
 *   fingerprint of the material sent) in one save of the record, unless
 *   the project is no longer held here, paused or missing, or a newer
 *   description was written since the claim;
 * - a failure marks the location failed with its sentence (retried after
 *   the next check); a server failure ends the run and backs the node off
 *   for one scan interval; a deleted server ends the run;
 * - anything refused before sending (spending limit, invalid request,
 *   unknown server, unreadable material, nothing to describe) is not
 *   counted: its ledger row is deleted and the run's count goes back by
 *   one; a ceiling or an invalid owner skips that owner for the rest of
 *   the run; nothing to describe clears the material fingerprint until
 *   the next check.
 *
 * The attempt is cleared in every case, and whether the run continues is
 * decided in the same transaction (`AnalysisDispatcher::continueRun()`).
 * Anything in that transaction that throws (for example the record's
 * publish) rolls all of it back and is logged by its class name only; a
 * second transaction then marks the location "could not be saved" and
 * ends the run. A throw in that second transaction is logged the same way
 * and the attempt is left to lapse. Nothing is broadcast.
 */
final class DescriptionWriter
{
    /** @return bool whether the run continues */
    public static function record(DescriptionClaim $claim, DescribeOutcome $outcome, CarbonInterface $now): bool
    {
        try {
            return DescribeLane::decide(
                $claim->nodeId,
                static fn (DescribeLane $lane): bool => self::write($lane, $claim, $outcome, $now),
            );
        } catch (Throwable $e) {
            self::log($e);
            self::saveFailed($claim, $now);

            return false;
        }
    }

    /** A record that threw is logged by its class name only. */
    private static function log(Throwable $e): void
    {
        Log::warning('project-portfolio: a description could not be recorded', ['exception' => $e::class]);
    }

    private static function write(DescribeLane $lane, DescriptionClaim $claim, DescribeOutcome $outcome, CarbonInterface $now): bool
    {
        $location = ProjectLocation::query()
            ->where('node_id', $claim->nodeId)
            ->where('project_id', $claim->projectId)
            ->lockForUpdate()
            ->first();

        if ($lane->attempt_id !== $claim->attemptId) {
            // The lease lapsed and the lane is no longer ours.
            self::releaseLocation($location, $claim);

            return false;
        }

        $lane->clearAttempt();

        // The project row is locked only while this attempt's location row
        // is still there: a writer whose row is gone (swept after a move
        // away) holds the gap a move back inserts the new row into, and
        // must not then wait for the project row that move holds.
        if ($location === null || $location->describe_attempt_id !== $claim->attemptId) {
            // Moved away, repointed or removed during the request.
            self::releaseLocation($location, $claim);

            return self::continueRun($lane, $now);
        }

        $project = Project::withTrashed()->where('id', $claim->projectId)->lockForUpdate()->first();
        if ($project === null || $project->trashed()) {
            // Removed during the request.
            self::releaseLocation($location, $claim);

            return self::continueRun($lane, $now);
        }

        $location->describe_attempt_id = null;

        match ($outcome->kind) {
            DescribeOutcome::ANSWERED => self::answered($claim, $outcome, $lane, $location, $project, $now),
            DescribeOutcome::FAILED   => self::failed($claim, $outcome, $lane, $location, $now),
            DescribeOutcome::REFUSED  => self::notSent($claim, $lane, $location, $now, (string) $outcome->message),
            default                   => self::nothingToDescribe($claim, $lane, $location),
        };

        $location->save();

        return self::continueRun($lane, $now);
    }

    private static function answered(
        DescriptionClaim $claim,
        DescribeOutcome $outcome,
        DescribeLane $lane,
        ProjectLocation $location,
        Project $project,
        CarbonInterface $now,
    ): void {
        $text = DescriptionText::clean((string) $outcome->answer);
        if ($text === null) {
            self::markFailed($location, DescribeFailures::NO_USABLE_TEXT, $now);

            return;
        }

        $verdict = Holding::verdict($project, $location, $claim->nodeId);
        $newer = $project->description_at !== null
            && ($claim->descriptionAtAtClaim === null || $project->description_at->greaterThan($claim->descriptionAtAtClaim));

        if ($verdict === HoldingVerdict::Superseded || $project->paused || $project->missing || $newer) {
            // Never replaces a description it no longer may.
            return;
        }

        $project->description = $text;
        $project->description_at = $now;
        $project->description_model = $claim->model;
        $project->description_fingerprint = $outcome->fingerprint;
        if ($verdict === HoldingVerdict::HoldsStale) {
            // A save publishes the whole row: restore this node's claim in
            // the same save rather than republish the stale one.
            $project->node_id = $location->node_id;
            $project->location_key = LocationKey::for((string) $location->node_id, (string) $location->path);
            $project->holder_epoch = (int) $location->holder_epoch;
        }
        $project->save();

        $location->describe_failed_at = null;
        $location->describe_reason = null;
    }

    private static function failed(
        DescriptionClaim $claim,
        DescribeOutcome $outcome,
        DescribeLane $lane,
        ProjectLocation $location,
        CarbonInterface $now,
    ): void {
        $kind = $outcome->failureKind ?? OneShotFailureKind::Failed;
        $message = (string) $outcome->message;

        switch ($kind) {
            case OneShotFailureKind::SpendingLimit:
            case OneShotFailureKind::InvalidRequest:
                self::notSent($claim, $lane, $location, $now, $message);
                $lane->run_skip_users = array_values(array_unique([...$lane->skippedOwners(), $claim->ownerId]));
                break;

            case OneShotFailureKind::UnknownServer:
                self::notSent($claim, $lane, $location, $now, $message);
                $lane->endRun(AnalysisDispatcher::END_SERVER_GONE, $now);
                break;

            case OneShotFailureKind::UnusableAnswer:
                self::markFailed($location, $message, $now);
                break;

            default:
                // Unreachable, timed out, server error or failed: it may
                // have reached the server, so it stays counted.
                self::markFailed($location, $message, $now);
                $lane->endRun(AnalysisDispatcher::END_SERVER_FAILED, $now);
                $lane->backoff_until = $now->copy()->addMinutes(NodeSettings::current()->scanIntervalMinutes);
                break;
        }
    }

    /** Refused before anything was sent: failed with $message, and not counted. */
    private static function notSent(DescriptionClaim $claim, DescribeLane $lane, ProjectLocation $location, CarbonInterface $now, string $message): void
    {
        self::markFailed($location, $message, $now);
        self::uncount($claim, $lane);
    }

    /** Nothing to describe: not a failure, not counted, and not a candidate until the next check. */
    private static function nothingToDescribe(DescriptionClaim $claim, DescribeLane $lane, ProjectLocation $location): void
    {
        $location->material_fingerprint = null;
        self::uncount($claim, $lane);
    }

    private static function uncount(DescriptionClaim $claim, DescribeLane $lane): void
    {
        DescriptionRequest::query()->where('attempt_id', $claim->attemptId)->delete();
        $lane->run_sent = max(0, (int) $lane->run_sent - 1);
    }

    private static function markFailed(ProjectLocation $location, string $message, CarbonInterface $now): void
    {
        $location->describe_failed_at = $now;
        $location->describe_reason = $message;
    }

    private static function continueRun(DescribeLane $lane, CarbonInterface $now): bool
    {
        $lane->save();

        return app(AnalysisDispatcher::class)->continueRun($lane, $now);
    }

    /** Clear this attempt from the location, if it still carries it. */
    private static function releaseLocation(?ProjectLocation $location, DescriptionClaim $claim): void
    {
        if ($location !== null && $location->describe_attempt_id === $claim->attemptId) {
            $location->describe_attempt_id = null;
            $location->save();
        }
    }

    /**
     * The record's save threw and everything was rolled back: mark the
     * location, release the attempt and end the run, in a transaction of
     * its own. The ledger row stays: the request was sent.
     */
    private static function saveFailed(DescriptionClaim $claim, CarbonInterface $now): void
    {
        try {
            DescribeLane::decide($claim->nodeId, static function (DescribeLane $lane) use ($claim, $now): void {
                $location = ProjectLocation::query()
                    ->where('node_id', $claim->nodeId)
                    ->where('project_id', $claim->projectId)
                    ->lockForUpdate()
                    ->first();

                if ($location !== null && $location->describe_attempt_id === $claim->attemptId) {
                    $location->describe_attempt_id = null;
                    self::markFailed($location, DescribeFailures::SAVE_FAILED, $now);
                    $location->save();
                }

                if ($lane->attempt_id === $claim->attemptId) {
                    $lane->clearAttempt();
                    if ($lane->run_id === $claim->runId && $lane->run_ended_at === null) {
                        $lane->endRun(AnalysisDispatcher::END_SAVE_FAILED, $now);
                    }
                    $lane->save();
                }
            });
        } catch (Throwable $e) {
            // The attempt lapses with its lease, and the next sweep ends the run.
            self::log($e);
        }
    }
}
