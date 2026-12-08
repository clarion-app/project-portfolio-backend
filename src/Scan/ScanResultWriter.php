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
 * same save. The record is saved only when it is dirty (a check with no
 * change publishes nothing); the location bookkeeping and the cleared
 * claim are always saved.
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
                    $record->save();
                }
                self::bookkeeping($row, $now, $interval);
                $row->save();

                return;
            }

            // A successful check.
            if ($verdict === HoldingVerdict::HoldsStale) {
                // The record moved on: reassert from this node's row.
                $record->node_id = $row->node_id;
                $record->location_key = LocationKey::for($row->node_id, (string) $row->path);
                $record->holder_epoch = (int) $row->holder_epoch;
            }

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
            $record->save(); // publishes only when dirty

            $row->fingerprint = $outcome->fingerprint;
            $row->uncommitted_fingerprint = $outcome->uncommittedFingerprint;
            $row->head_oid = $outcome->headOid;
            $row->error_code = null;
            $row->error_message = null;
            $row->consecutive_failures = 0;
            $row->last_success_at = $now;
            self::bookkeeping($row, $now, $interval);
            $row->save();
        });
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
}
