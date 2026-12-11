<?php

namespace ClarionApp\ProjectPortfolio\Console;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Scan\CheckTimeout;
use ClarionApp\ProjectPortfolio\Scan\HolderReconciler;
use ClarionApp\ProjectPortfolio\Scan\ProjectChecker;
use ClarionApp\ProjectPortfolio\Scan\RunClock;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use ClarionApp\ProjectPortfolio\Scan\ScanOutcome;
use ClarionApp\ProjectPortfolio\Scan\ScanResultWriter;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `project-portfolio:scan` — the scheduled sweep (SCAN steps 1-4). Step 2,
 * the holder clean-up, runs over this node's location rows before the
 * candidates are picked (no file is touched, no git runs).
 *
 * A null node id exits 0 (SCAN step 1). Otherwise a loop that stops
 * starting checks once the run's monotonic elapsed time reaches
 * `run_seconds` (R8). Each tick reads a batch of 20 due candidates
 * (this node's locations that are due — the stored next check has come,
 * or the last check is at least the interval in effect ago, read once
 * per run — whose claim is free or expired,
 * joined to a live, not-paused project; ordered by `next_check_at` then
 * `project_id` — longest waiting first, FR-011), claims them in turn
 * (compare-and-set), re-reads the project after a won claim and takes
 * the verdict (`Superseded` → release and skip, R8), and runs one
 * `ProjectChecker::checkClaimed()` per tick. Any `Throwable` from one
 * project is caught, recorded as `git_failed`/`check_timeout` on that
 * project, and the loop continues (FR-019, SC-005). A tick in which no
 * candidate can be claimed stops the run, so a run never spins on held
 * claims. Unreached projects stay due (SCAN step 4).
 */
class ScanProjectsCommand extends Command
{
    protected $signature = 'project-portfolio:scan';

    protected $description = 'Check this node due projects (the scheduled sweep)';

    public function handle(RunClock $clock): int
    {
        $nodeId = NodeIdentity::current();
        if ($nodeId === null) {
            return self::SUCCESS;
        }

        // SCAN step 2: the holder clean-up, over this node's location rows,
        // each in its own transaction (no file is touched, no git runs).
        HolderReconciler::reconcile($nodeId);

        $runSeconds = (int) config('project-portfolio.run_seconds', 45);

        // The scan interval in effect, read once for the run: a location
        // checked at least this long ago is due even when its stored next
        // check (stamped under a longer interval) is still ahead.
        $interval = NodeSettings::current()->scanIntervalMinutes;

        while (true) {
            // The run stops starting checks at `run_seconds` (R8).
            if ($clock->elapsedSeconds() >= $runSeconds) {
                break;
            }

            $candidates = $this->dueCandidates($nodeId, $interval);
            if ($candidates === []) {
                break;
            }

            // Claim each in turn; the first won claim is checked this tick.
            $acted = false;
            foreach ($candidates as $projectId) {
                $token = ScanClaims::claim($nodeId, $projectId);
                if ($token === null) {
                    continue; // held by an unexpired other
                }

                if ($this->verdictAfterClaim($nodeId, $projectId, $token) === 'skip') {
                    continue; // released; take the next candidate
                }

                $this->checkOne($nodeId, $projectId, $token);
                $acted = true;
                break;
            }

            if (! $acted) {
                break; // nothing claimable (all held, or all Superseded)
            }
        }

        return self::SUCCESS;
    }

    /**
     * The holder check after the claim (R8). Returns 'check' when the
     * check may run; 'skip' (having released the claim) when the project
     * is gone or trashed, or the verdict is `Superseded` (moved away
     * since the candidate was read — the clean-up drops the row).
     */
    private function verdictAfterClaim(string $nodeId, string $projectId, string $token): string
    {
        $record = Project::withTrashed()->where('id', $projectId)->first();
        $row = ProjectLocation::where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->first();

        if ($record === null || $record->trashed() || $row === null) {
            ScanClaims::release($nodeId, $projectId, $token);

            return 'skip';
        }

        if (Holding::verdict($record, $row, $nodeId) === HoldingVerdict::Superseded) {
            ScanClaims::release($nodeId, $projectId, $token);

            return 'skip';
        }

        return 'check';
    }

    /**
     * One check and its write. Any `Throwable` from the check is caught
     * and recorded as `git_failed`/`check_timeout` on the project
     * (FR-019, SC-005); a `Throwable` from the write releases the claim
     * so the row is not stuck (the next run re-checks it).
     */
    private function checkOne(string $nodeId, string $projectId, string $token): void
    {
        try {
            $outcome = ProjectChecker::checkClaimed($nodeId, $projectId);
        } catch (\Throwable $e) {
            $outcome = $e instanceof CheckTimeout
                ? ScanOutcome::error('check_timeout')
                : ScanOutcome::error('git_failed');
        }

        try {
            ScanResultWriter::write($nodeId, $projectId, $token, $outcome);
        } catch (\Throwable $e) {
            ScanClaims::release($nodeId, $projectId, $token);
        }
    }

    /**
     * SCAN step 3: the due candidates, read in batches of 20 so two runs
     * interleave instead of colliding. This node's locations that are
     * due, whose claim is free or expired and that no pull holds, joined to
     * a live, not-paused project; ordered by `next_check_at` then
     * `project_id`.
     *
     * @return list<string>
     */
    private function dueCandidates(string $nodeId, int $interval): array
    {
        $now = now();
        $checkedBefore = $now->copy()->subMinutes($interval);

        return DB::table('project_portfolio_locations')
            ->join('project_portfolio_projects', static function ($join): void {
                $join->on('project_portfolio_projects.id', '=', 'project_portfolio_locations.project_id')
                    ->whereNull('project_portfolio_projects.deleted_at');
            })
            ->where('project_portfolio_locations.node_id', $nodeId)
            ->where(static function ($q) use ($now, $checkedBefore): void {
                $q->where('project_portfolio_locations.next_check_at', '<=', $now)
                    ->orWhere(static function ($q) use ($checkedBefore): void {
                        $q->whereNotNull('project_portfolio_locations.last_checked_at')
                            ->where('project_portfolio_locations.last_checked_at', '<=', $checkedBefore);
                    });
            })
            ->where(static function ($q): void {
                $q->whereNull('project_portfolio_locations.claimed_until')
                    ->orWhere('project_portfolio_locations.claimed_until', '<', now());
            })
            ->where(static function ($q): void {
                $q->whereNull('project_portfolio_locations.pull_until')
                    ->orWhere('project_portfolio_locations.pull_until', '<', now());
            })
            ->where('project_portfolio_projects.paused', false)
            ->orderBy('project_portfolio_locations.next_check_at')
            ->orderBy('project_portfolio_locations.project_id')
            ->limit(20)
            ->pluck('project_portfolio_locations.project_id')
            ->all();
    }
}
