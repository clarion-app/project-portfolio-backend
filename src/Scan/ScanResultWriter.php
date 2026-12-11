<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Models\NoteListing;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Notes\NoteListingCodec;
use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The writer fence. One transaction: lock the location row,
 * then the project row; discard when the location is gone, the claim
 * token is not ours, the project is absent or trashed, or
 * `Holding::verdict()` is `Superseded` (moved away during the check).
 * On `HoldsStale` the holder triple is restored from the location in the
 * same save (a holder reassert is never coalesced). The
 * record is saved only when it is dirty (a check with no change
 * publishes nothing); the location bookkeeping and the cleared claim are
 * always saved.
 *
 * Coalescible differences are held while
 * `coalesced_publish_at` is newer than now − 60 minutes: the bridged row
 * is not touched and the per-node fingerprints are left at their old
 * values, so the next check still sees the change and saves it once the
 * hour has passed. A saved coalescible difference sets
 * `coalesced_publish_at = now` (at most one per hour, ≤ 24 a day).
 *
 * The material fingerprint is stored on every successful check, held or
 * saved; it is per node and never published.
 *
 * The change-note state is recorded on every successful check, held or
 * saved (it is per node and never published): with no starting point, or
 * one of the other kind, the starting point is set silently from what the
 * check saw (plus the listing for a plain directory); otherwise what the
 * check saw is stored and a note is owed from the first check that saw it
 * differ from the starting point, until it is equal again. Nothing on the
 * note side makes the write fail.
 *
 * An error or missing outcome keeps the stored facts: the error is
 * recorded (the consecutive failures count), or `missing` is set, and
 * the next check is at the interval. Neither touches the note columns.
 */
final class ScanResultWriter
{
    public static function write(string $nodeId, string $projectId, string $claimToken, ScanOutcome $outcome): void
    {
        // Read before the transaction: a plain read that takes no lock.
        $interval = NodeSettings::current()->scanIntervalMinutes;

        DB::transaction(function () use ($nodeId, $projectId, $claimToken, $outcome, $interval): void {
            $row = ProjectLocation::where('node_id', $nodeId)
                ->where('project_id', $projectId)
                ->lockForUpdate()
                ->first();
            if ($row === null || (string) $row->claim_token !== $claimToken) {
                return; // the location is gone, or the claim is not ours
            }

            $record = Project::withTrashed()->where('id', $projectId)->lockForUpdate()->first();
            if ($record === null || $record->trashed()) {
                ScanClaims::release($nodeId, $projectId, $claimToken);

                return;
            }

            $verdict = Holding::verdict($record, $row, $nodeId);
            if ($verdict === HoldingVerdict::Superseded) {
                ScanClaims::release($nodeId, $projectId, $claimToken);

                return;
            }

            $now = now();

            if ($outcome->errorCode !== null) {
                // A failed check: the facts are kept, the error is
                // recorded, the next check is at the interval.
                $row->error_code = $outcome->errorCode;
                $row->error_message = $outcome->errorMessage;
                $row->consecutive_failures = ((int) $row->consecutive_failures) + 1;
                self::bookkeeping($row, $now, $interval);
                $row->save();

                return;
            }

            if ($outcome->missing) {
                // Absent: `missing` is set (the facts are kept), the next
                // check is at the interval.
                if (! $record->missing) {
                    $record->missing = true;
                    if ($verdict === HoldingVerdict::HoldsStale) {
                        // A save publishes the whole row, so restore
                        // this node's claim in the same save rather than
                        // republish the stale one.
                        self::reassert($record, $row);
                    }
                    $record->save();
                }
                self::bookkeeping($row, $now, $interval);
                $row->save();

                return;
            }

            // A successful check.
            if ($record->kind !== null && $record->kind !== $outcome->kind) {
                // A kind change: no earlier pull state is shown again.
                self::clearPullHistory($row);
            }

            $reassert = false;
            if ($verdict === HoldingVerdict::HoldsStale) {
                // The record moved on: reassert from this node's row
                // (a holder reassert is never coalesced).
                $reassert = true;
                self::reassert($record, $row);
            }

            $coalescible = self::isCoalescible($record, $row, $outcome);

            if ($coalescible && ! $reassert && self::withinCoalescingWindow($row, $now)) {
                // Held. The bridged row is not touched and the
                // per-node fingerprints are left at their old values, so
                // the next check still sees the change and saves it once
                // the hour has passed (a change reverted within the hour
                // nets to no change). The per-node bookkeeping, the
                // cleared error and the claim are written as usual.
                $row->error_code = null;
                $row->error_message = null;
                $row->consecutive_failures = 0;
                $row->last_success_at = $now;
                // The material fingerprint is per node and never
                // published, so it is not held.
                $row->material_fingerprint = $outcome->materialFingerprint;
                self::noteState($row, $nodeId, $projectId, $outcome, $now);
                self::bookkeeping($row, $now, $interval);
                $row->save();

                return;
            }

            self::fillRecord($record, $outcome);
            $record->save(); // publishes only when dirty

            if ($coalescible) {
                // The saved coalescible difference opens the window.
                $row->coalesced_publish_at = $now;
            }

            $row->fingerprint = $outcome->fingerprint;
            $row->uncommitted_fingerprint = $outcome->uncommittedFingerprint;
            $row->head_oid = $outcome->headOid;
            $row->material_fingerprint = $outcome->materialFingerprint;
            $row->error_code = null;
            $row->error_message = null;
            $row->consecutive_failures = 0;
            $row->last_success_at = $now;
            self::noteState($row, $nodeId, $projectId, $outcome, $now);
            self::bookkeeping($row, $now, $interval);
            $row->save();
        });
    }

    /**
     * The change-note columns of a successful check (the location row is
     * locked, then the project; the listing comes last).
     *
     * - No starting point, or one of another kind: the starting point is
     *   what the check saw, seen = the same, nothing owed. A row with no
     *   starting point whose hour anchor is set (a row a move created)
     *   moves the anchor to this check's time.
     * - Otherwise seen = what the check saw; owed from now when it differs
     *   from the starting point and was not owed yet, kept while it
     *   differs, cleared when equal.
     *
     * A check that could not compute its note fingerprint leaves every
     * note column as it was.
     */
    private static function noteState(ProjectLocation $row, string $nodeId, string $projectId, ScanOutcome $outcome, Carbon $now): void
    {
        $seen = $outcome->noteFingerprint;
        if ($seen === null || ($outcome->kind !== 'git' && $outcome->kind !== 'plain')) {
            return;
        }

        if ($row->note_base_fingerprint === null || $row->note_base_kind !== $outcome->kind) {
            if ($row->note_base_fingerprint === null && $row->note_hour_from !== null) {
                $row->note_hour_from = $now;
            }

            $git = $outcome->kind === 'git';
            $row->note_base_kind = $outcome->kind;
            $row->note_base_fingerprint = $seen;
            $row->note_base_head_oid = $git ? $outcome->headOid : null;
            $row->note_base_branch = $git && ! $outcome->gitDetached ? $outcome->gitBranch : null;
            $row->note_base_detached = $git && $outcome->gitDetached;
            $row->note_base_uncommitted_count = $git ? (int) $outcome->noteUncommittedCount : null;
            $row->note_base_at = $now;
            $row->note_seen_fingerprint = $seen;
            $row->note_owed_since = null;

            if (! $git) {
                self::storeListing($nodeId, $projectId, $seen, $outcome);
            }

            return;
        }

        $row->note_seen_fingerprint = $seen;
        if ($seen === $row->note_base_fingerprint) {
            $row->note_owed_since = null;
        } elseif ($row->note_owed_since === null) {
            $row->note_owed_since = $now;
        }
    }

    /**
     * Store a plain starting point's listing: one upsert on the primary
     * key while the location row is locked (never insert-or-ignore then
     * lock). A listing the codec refuses (too large) is not stored, and
     * any listing of the project is deleted, so a stale one is never
     * taken for this starting point. Any other failure is logged and the
     * scan's write goes on (in its own savepoint, so the rest of the write
     * is kept); a deadlock, which has already rolled the whole transaction
     * back, is passed on like any other failed write.
     */
    private static function storeListing(string $nodeId, string $projectId, string $fingerprint, ScanOutcome $outcome): void
    {
        $files = $outcome->plainFiles;
        try {
            $entries = $files === null ? null : NoteListingCodec::encode($files);
        } catch (Throwable) {
            $entries = null;
        }

        try {
            DB::transaction(static function () use ($nodeId, $projectId, $fingerprint, $files, $entries, $outcome): void {
                if ($entries === null) {
                    NoteListing::where('node_id', $nodeId)->where('project_id', $projectId)->delete();

                    return;
                }

                NoteListing::query()->upsert([[
                    'node_id'     => $nodeId,
                    'project_id'  => $projectId,
                    'fingerprint' => $fingerprint,
                    'entries'     => $entries,
                    'entry_count' => count((array) $files),
                    'capped'      => $outcome->fileCountCapped,
                ]], ['node_id', 'project_id'], ['fingerprint', 'entries', 'entry_count', 'capped', 'updated_at']);
            });
        } catch (DeadlockException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('project-portfolio: a starting listing could not be stored', ['exception' => $e::class]);
        }
    }

    /**
     * Fill the bridged record from a successful check's outcome (the
     * other kind's columns are nulled; `missing` is cleared).
     */
    private static function fillRecord(Project $record, ScanOutcome $outcome): void
    {
        $record->kind = $outcome->kind;
        if ($outcome->kind === 'git') {
            $record->plain_newest_mtime = null;
            $record->git_branch = $outcome->gitBranch;
            $record->git_detached = $outcome->gitDetached;
            $record->git_has_upstream = $outcome->gitHasUpstream;
            $record->git_ahead = $outcome->gitAhead;
            $record->git_behind = $outcome->gitBehind;
            $record->git_uncommitted = $outcome->gitUncommitted;
            $record->git_uncommitted_since = self::ts($outcome->gitUncommittedSinceTs);
            $record->git_last_commit_at = self::ts($outcome->gitLastCommitAtTs);
            $record->git_last_commit_subject = $outcome->gitLastCommitSubject;
            $record->git_commits_7d = $outcome->gitCommits7d;
            $record->git_commits_30d = $outcome->gitCommits30d;
        } else {
            $record->git_branch = null;
            $record->git_detached = false;
            $record->git_has_upstream = false;
            $record->git_ahead = null;
            $record->git_behind = null;
            $record->git_uncommitted = null;
            $record->git_uncommitted_since = null;
            $record->git_last_commit_at = null;
            $record->git_last_commit_subject = null;
            $record->git_commits_7d = null;
            $record->git_commits_30d = null;
            $record->plain_newest_mtime = self::ts($outcome->plainNewestMtimeTs);
        }

        $record->manifest_kind = $outcome->manifestKind;
        $record->manifest_name = $outcome->manifestName;
        $record->manifest_description = $outcome->manifestDescription;
        $record->languages = $outcome->languages;
        $record->file_count = $outcome->fileCount;
        $record->file_count_capped = $outcome->fileCountCapped;
        $record->last_change_at = self::ts($outcome->lastChangeAtTs);
        $record->missing = false;
    }

    /**
     * A difference between the computed and stored bridged values is
     * coalescible when the check is not a first check and either the
     * project is plain (any listing change) or it is git with HEAD and
     * branch unchanged (with HEAD and branch fixed, every other bridged
     * value is determined by the uncommitted part, the commit counts and,
     * while pulling is on for the node, ahead/behind, which are the
     * coalescible fields). A missing flip, a kind change,
     * a new HEAD or a different branch is never coalescible. True only
     * when there is a difference (a check with no change is not one).
     */
    private static function isCoalescible(Project $record, ProjectLocation $row, ScanOutcome $outcome): bool
    {
        if ($row->fingerprint === null) {
            return false; // first check (add, move)
        }
        if ($record->missing) {
            return false; // a missing flip is not coalesced
        }
        if ($record->kind !== $outcome->kind) {
            return false; // a kind change is not coalesced
        }

        if ($outcome->kind === 'plain') {
            // Any listing change (the fingerprint covers the listing, the
            // count, the newest mtime, the manifest and the languages).
            return $row->fingerprint !== $outcome->fingerprint;
        }

        // git: a new HEAD or a different branch is not coalesced.
        if ($row->head_oid !== $outcome->headOid) {
            return false;
        }
        if ($record->git_branch !== $outcome->gitBranch) {
            return false;
        }

        // And there is a difference: the uncommitted part (the
        // fingerprint) or the commit counts (which age out of their
        // windows between checks).
        if ($row->fingerprint !== $outcome->fingerprint
            || $record->git_commits_7d !== $outcome->gitCommits7d
            || $record->git_commits_30d !== $outcome->gitCommits30d) {
            return true;
        }

        // While pulling is on for the node, ahead/behind changed only by a
        // fetch (the pull's or the user's own) is held too; with it off,
        // such a change is shared at once.
        return PullSettings::nodeEnabled()
            && (self::count($record->git_ahead) !== $outcome->gitAhead
                || self::count($record->git_behind) !== $outcome->gitBehind);
    }

    private static function count(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    /**
     * Forget the pull history of a project whose kind changed (git ↔
     * plain): every result column, the failures, the interrupted mark and
     * the commits it named. The switch and the due time are kept.
     */
    private static function clearPullHistory(ProjectLocation $row): void
    {
        foreach ([
            'pull_result', 'pull_message', 'pull_result_at', 'pull_commits',
            'pull_ahead', 'pull_behind', 'pull_fetched_at', 'pull_remote_key',
            'pull_interrupted_at', 'pull_update_from', 'pull_update_to',
        ] as $column) {
            $row->{$column} = null;
        }
        $row->pull_failures = 0;
    }

    /**
     * A coalescible difference is held while `coalesced_publish_at`
     * is newer than now − 60 minutes (saved at most once per hour).
     */
    private static function withinCoalescingWindow(ProjectLocation $row, Carbon $now): bool
    {
        $at = $row->coalesced_publish_at;

        return $at !== null && $at->copy()->addMinutes(60) > $now;
    }

    /** The location check bookkeeping (and the cleared claim). */
    private static function bookkeeping(ProjectLocation $row, Carbon $now, int $interval): void
    {
        $row->last_checked_at = $now;
        $row->next_check_at = $now->copy()->addMinutes($interval);
        $row->check_requested_at = null;
        $row->claim_token = null;
        $row->claimed_until = null;
    }

    /** A raw timestamp (seconds) to the stored `Y-m-d H:i:s` form (UTC). */
    private static function ts(?int $ts): ?Carbon
    {
        return $ts === null ? null : Carbon::createFromTimestamp($ts, 'UTC');
    }

    /** Restore the holder triple from this node's location row. */
    private static function reassert(Project $record, ProjectLocation $row): void
    {
        $record->node_id = $row->node_id;
        $record->location_key = LocationKey::for($row->node_id, (string) $row->path);
        $record->holder_epoch = (int) $row->holder_epoch;
    }
}
