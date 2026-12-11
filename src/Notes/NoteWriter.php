<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonInterface;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\NoteListing;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Records one change-note attempt, fenced, in one transaction that locks
 * the lane, then the location, then the project (and, through the location
 * lock, the plain starting listing):
 *
 * 1. the lane's attempt must still be this one (else the lease lapsed:
 *    discard);
 * 2. the location must still carry this attempt (else it was removed,
 *    moved away or repointed: discard);
 * 3. the project must be live (else discard).
 *
 * A usable answer is further discarded, the starting point unchanged and
 * no failure marked, when the project is no longer held here, paused or
 * missing, when its starting point changed since the claim, or when a
 * note of it was written within the hour (or it moved here within the
 * hour). Otherwise one note is inserted (its id derived from the attempt,
 * so the same attempt can never write two), dated no earlier than the
 * latest note, and the starting point becomes exactly the state the
 * material was read from.
 *
 * A failure marks the location failed with its sentence, exactly as a
 * description's would (a server failure ends the run and backs the node
 * off; a deleted server ends the run; a ceiling or an invalid owner skips
 * the owner; anything refused before sending is not counted). Nothing to
 * note clears what is owed until the scan sees a change; a rebase sets the
 * starting point to the current state; neither is counted.
 *
 * The attempt is cleared in every case, and whether the run continues is
 * decided in the same transaction (`AnalysisDispatcher::continueRun()`).
 * Anything that throws there (for example the note's publish) rolls all of
 * it back and is logged by its class name only; a second transaction then
 * marks the location "could not be saved" and ends the run. Nothing is
 * broadcast.
 */
final class NoteWriter
{
    private const NOTE_ID_PREFIX = 'project-portfolio/change-note/';

    /** @return bool whether the run continues */
    public static function record(NoteClaim $claim, NoteOutcome $outcome, CarbonInterface $now): bool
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

    /** The note id of an attempt: the same attempt always gives the same id. */
    public static function noteId(string $attemptId): string
    {
        return (string) Uuid::uuid5(Uuid::NAMESPACE_URL, self::NOTE_ID_PREFIX.$attemptId);
    }

    private static function log(Throwable $e): void
    {
        Log::warning('project-portfolio: a change note could not be recorded', ['exception' => $e::class]);
    }

    private static function write(DescribeLane $lane, NoteClaim $claim, NoteOutcome $outcome, CarbonInterface $now): bool
    {
        $location = ProjectLocation::query()
            ->where('node_id', $claim->nodeId)
            ->where('project_id', $claim->projectId)
            ->lockForUpdate()
            ->first();

        if ($lane->attempt_id !== $claim->attemptId) {
            self::releaseLocation($location, $claim);

            return false;
        }

        $lane->clearAttempt();

        // The project row is locked only while this attempt's location row
        // is still there: a writer whose row is gone (swept after a move
        // away) holds the gap a move back inserts the new row into, and
        // must not then wait for the project row that move holds.
        if ($location === null || $location->note_attempt_id !== $claim->attemptId) {
            self::releaseLocation($location, $claim);

            return self::continueRun($lane, $now);
        }

        $project = Project::withTrashed()->where('id', $claim->projectId)->lockForUpdate()->first();
        if ($project === null || $project->trashed()) {
            self::releaseLocation($location, $claim);

            return self::continueRun($lane, $now);
        }

        $location->note_attempt_id = null;

        match ($outcome->kind) {
            NoteOutcome::ANSWERED => self::answered($claim, $outcome, $location, $project, $now),
            NoteOutcome::FAILED   => self::failed($claim, $outcome, $lane, $location, $now),
            NoteOutcome::REFUSED  => self::notSent($claim, $lane, $location, $now, (string) $outcome->message),
            NoteOutcome::REBASE   => self::rebase($claim, $outcome, $lane, $location),
            default               => self::nothing($claim, $lane, $location),
        };

        $location->save();

        return self::continueRun($lane, $now);
    }

    private static function answered(NoteClaim $claim, NoteOutcome $outcome, ProjectLocation $location, Project $project, CarbonInterface $now): void
    {
        $material = $outcome->material;
        $base = $outcome->base;
        if ($material === null || $base === null) {
            self::markFailed($location, NoteFailures::NO_USABLE_TEXT, $now);

            return;
        }

        if (Holding::verdict($project, $location, $claim->nodeId) === HoldingVerdict::Superseded
            || $project->paused || $project->missing
            || $location->note_base_fingerprint !== $claim->baseFingerprint
            || ! self::hourlyOpen($project, $location, $now)) {
            // Never written: the starting point stays, nothing is marked.
            return;
        }

        $text = NoteText::clean((string) $outcome->answer);
        if ($text === null) {
            self::markFailed($location, NoteFailures::NO_USABLE_TEXT, $now);

            return;
        }

        $periodEnd = $material->periodEnd;
        $since = $location->note_base_at ?? $periodEnd;
        $latest = NoteNeed::latestWrittenAt($claim->projectId);
        $writtenAt = $latest !== null && $latest->greaterThan($now) ? $latest : $now;

        ChangeNote::query()->create([
            'id'           => self::noteId($claim->attemptId),
            'user_id'      => (string) $project->user_id,
            'project_id'   => (string) $project->id,
            'text'         => $text,
            'written_at'   => $writtenAt,
            'period_start' => $since->greaterThan($periodEnd) ? $periodEnd : $since,
            'period_end'   => $periodEnd,
            'model'        => $claim->model,
            'change_kind'  => $material->changeKind,
        ]);

        self::setBase($location, $base);
        $location->note_failed_at = null;
        $location->note_reason = null;
    }

    private static function failed(NoteClaim $claim, NoteOutcome $outcome, DescribeLane $lane, ProjectLocation $location, CarbonInterface $now): void
    {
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
    private static function notSent(NoteClaim $claim, DescribeLane $lane, ProjectLocation $location, CarbonInterface $now, string $message): void
    {
        self::markFailed($location, $message, $now);
        self::uncount($claim, $lane);
    }

    /** The project looks like its starting point: nothing is owed until the scan sees a change; not counted. */
    private static function nothing(NoteClaim $claim, DescribeLane $lane, ProjectLocation $location): void
    {
        if ($location->note_base_fingerprint === $claim->baseFingerprint) {
            $location->note_seen_fingerprint = $location->note_base_fingerprint;
            $location->note_owed_since = null;
        }
        self::uncount($claim, $lane);
    }

    /** The starting point cannot be compared with: the current state becomes it; not counted. */
    private static function rebase(NoteClaim $claim, NoteOutcome $outcome, DescribeLane $lane, ProjectLocation $location): void
    {
        if ($outcome->base !== null && $location->note_base_fingerprint === $claim->baseFingerprint) {
            self::setBase($location, $outcome->base);
        }
        self::uncount($claim, $lane);
    }

    /**
     * The starting point becomes $base: what was seen is the same, nothing
     * is owed. A plain directory's listing is written with it (or removed
     * when it was too large to store), under the location lock already held.
     */
    private static function setBase(ProjectLocation $location, NoteBase $base): void
    {
        $location->note_base_kind = $base->kind;
        $location->note_base_fingerprint = $base->fingerprint;
        $location->note_base_head_oid = $base->headOid;
        $location->note_base_branch = $base->detached ? null : $base->branch;
        $location->note_base_detached = $base->detached;
        $location->note_base_uncommitted_count = $base->kind === 'git' ? $base->uncommittedCount : null;
        $location->note_base_at = $base->at;
        $location->note_seen_fingerprint = $base->fingerprint;
        $location->note_owed_since = null;

        if ($base->kind !== 'plain') {
            return;
        }

        $listing = NoteListing::query()
            ->where('node_id', $location->node_id)
            ->where('project_id', $location->project_id);

        if ($base->listing === null) {
            $listing->delete();

            return;
        }

        NoteListing::query()->upsert([[
            'node_id'     => (string) $location->node_id,
            'project_id'  => (string) $location->project_id,
            'fingerprint' => $base->fingerprint,
            'entries'     => $base->listing,
            'entry_count' => $base->listingCount,
            'capped'      => $base->listingCapped,
        ]], ['node_id', 'project_id'], ['fingerprint', 'entries', 'entry_count', 'capped', 'updated_at']);
    }

    /** The hourly rule again, under the project lock: no live note and no move-in within the hour. */
    private static function hourlyOpen(Project $project, ProjectLocation $location, CarbonInterface $now): bool
    {
        return NoteNeed::hourlyOpen($project, $location, $now);
    }

    private static function uncount(NoteClaim $claim, DescribeLane $lane): void
    {
        DescriptionRequest::query()->where('attempt_id', $claim->attemptId)->delete();
        $lane->run_sent = max(0, (int) $lane->run_sent - 1);
    }

    private static function markFailed(ProjectLocation $location, string $message, CarbonInterface $now): void
    {
        $location->note_failed_at = $now;
        $location->note_reason = $message;
    }

    private static function continueRun(DescribeLane $lane, CarbonInterface $now): bool
    {
        $lane->save();

        return app(AnalysisDispatcher::class)->continueRun($lane, $now);
    }

    /** Clear this attempt from the location, if it still carries it. */
    private static function releaseLocation(?ProjectLocation $location, NoteClaim $claim): void
    {
        if ($location !== null && $location->note_attempt_id === $claim->attemptId) {
            $location->note_attempt_id = null;
            $location->save();
        }
    }

    /**
     * The record threw and everything was rolled back: mark the location,
     * release the attempt and end the run, in a transaction of its own. The
     * ledger row stays: the request was sent. A throw here is logged the
     * same way and the attempt is left to lapse.
     */
    private static function saveFailed(NoteClaim $claim, CarbonInterface $now): void
    {
        try {
            DescribeLane::decide($claim->nodeId, static function (DescribeLane $lane) use ($claim, $now): void {
                $location = ProjectLocation::query()
                    ->where('node_id', $claim->nodeId)
                    ->where('project_id', $claim->projectId)
                    ->lockForUpdate()
                    ->first();

                if ($location !== null && $location->note_attempt_id === $claim->attemptId) {
                    $location->note_attempt_id = null;
                    self::markFailed($location, NoteFailures::SAVE_FAILED, $now);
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
            self::log($e);
        }
    }
}
