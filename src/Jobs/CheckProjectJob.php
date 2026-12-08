<?php

namespace ClarionApp\ProjectPortfolio\Jobs;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Scan\ProjectChecker;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use ClarionApp\ProjectPortfolio\Scan\ScanResultWriter;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued by an add (and, later, a move, a check-now and a resume) to run
 * one check of the project on this node. `tries = 1` (R8): a check that
 * fails is not retried; the next scheduled sweep re-checks.
 *
 * The guards (research R8): node id null, project gone or paused,
 * location absent, claim not won, or verdict `Superseded` after the
 * claim (moved away since it was queued) → return (releasing a won
 * claim). Otherwise the same `checkClaimed()`.
 */
class CheckProjectJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A check is not retried; the next scheduled sweep re-checks. */
    public int $tries = 1;

    public function __construct(
        public string $projectId,
    ) {
    }

    public function handle(): void
    {
        $nodeId = NodeIdentity::current();
        if ($nodeId === null) {
            return;
        }

        $project = Project::where('id', $this->projectId)->first();
        if ($project === null || $project->paused) {
            return;
        }

        $location = ProjectLocation::where('node_id', $nodeId)
            ->where('project_id', $this->projectId)
            ->first();
        if ($location === null) {
            return;
        }

        $token = ScanClaims::claim($nodeId, $this->projectId);
        if ($token === null) {
            return;
        }

        try {
            // The holder check after the claim (research R8).
            $record = Project::withTrashed()->where('id', $this->projectId)->first();
            $row = ProjectLocation::where('node_id', $nodeId)
                ->where('project_id', $this->projectId)
                ->first();
            if ($record === null || $record->trashed() || $row === null) {
                ScanClaims::release($nodeId, $this->projectId, $token);

                return;
            }

            if (Holding::verdict($record, $row, $nodeId) === HoldingVerdict::Superseded) {
                ScanClaims::release($nodeId, $this->projectId, $token);

                return;
            }

            $outcome = ProjectChecker::checkClaimed($nodeId, $this->projectId);
            ScanResultWriter::write($nodeId, $this->projectId, $token, $outcome);
        } catch (\Throwable $e) {
            // A check that throws (a git failure is already an outcome;
            // this is the safety net): release the claim, and let the
            // sweep re-check (tries = 1: the failed job is not retried).
            ScanClaims::release($nodeId, $this->projectId, $token);

            throw $e;
        }
    }
}
