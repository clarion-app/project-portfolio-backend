<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * SCAN step 7: the writer fence. One transaction: lock the location row,
 * then the project row; discard when the location is gone, the claim
 * token is not ours, the project is absent or trashed, or
 * `Holding::verdict()` is `Superseded` (moved away during the check).
 * On `HoldsStale` the holder triple is restored from the location in the
 * same save (a holder reassert is never coalesced, research R3). The
 * record is saved only when it is dirty (a check with no change
 * publishes nothing); the location bookkeeping and the cleared claim are
 * always saved.
 *
 * Coalescible differences (research R3) are held while
 * `coalesced_publish_at` is newer than now − 60 minutes: the bridged row
 * is not touched and the per-node fingerprints are left at their old
 * values, so the next check still sees the change and saves it once the
 * hour has passed. A saved coalescible difference sets
 * `coalesced_publish_at = now` (at most one per hour, ≤ 24 a day).
 *
 * The material fingerprint is stored on every successful check, held or
 * saved; it is per node and never published.
 *
 * An error or missing outcome keeps the stored facts: the error is
 * recorded (the consecutive failures count), or `missing` is set, and
 * the next check is at the interval.
 */
final class ScanResultWriter
{
    public static function write(string $nodeId, string $projectId, string $claimToken, ScanOutcome $outcome): void
    {
        DB::transaction(function () use ($nodeId, $projectId, $claimToken, $outcome): void {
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
            $interval = (int) config('project-portfolio.scan_interval_minutes', 15);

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
                        // R17: a save publishes the whole row, so restore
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
            $reassert = false;
            if ($verdict === HoldingVerdict::HoldsStale) {
                // The record moved on: reassert from this node's row
                // (a holder reassert is never coalesced, research R3).
                $reassert = true;
                self::reassert($record, $row);
            }

            $coalescible = self::isCoalescible($record, $row, $outcome);

            if ($coalescible && ! $reassert && self::withinCoalescingWindow($row, $now)) {
                // R3: held. The bridged row is not touched and the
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
                self::bookkeeping($row, $now, $interval);
                $row->save();

                return;
            }

            self::fillRecord($record, $outcome);
            $record->save(); // publishes only when dirty

            if ($coalescible) {
                // R3: the saved coalescible difference opens the window.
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
            self::bookkeeping($row, $now, $interval);
            $row->save();
        });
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
     * R3: a difference between the computed and stored bridged values is
     * coalescible when the check is not a first check and either the
     * project is plain (any listing change) or it is git with HEAD and
     * branch unchanged (with HEAD and branch fixed, every other bridged
     * value is determined by the uncommitted part and the commit counts,
     * which are the coalescible fields). A missing flip, a kind change,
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
        return $row->fingerprint !== $outcome->fingerprint
            || $record->git_commits_7d !== $outcome->gitCommits7d
            || $record->git_commits_30d !== $outcome->gitCommits30d;
    }

    /**
     * R3: a coalescible difference is held while `coalesced_publish_at`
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

    /** R17: restore the holder triple from this node's location row. */
    private static function reassert(Project $record, ProjectLocation $row): void
    {
        $record->node_id = $row->node_id;
        $record->location_key = LocationKey::for($row->node_id, (string) $row->path);
        $record->holder_epoch = (int) $row->holder_epoch;
    }
}
