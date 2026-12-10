<?php

namespace ClarionApp\ProjectPortfolio\Jobs;

use ClarionApp\ProjectPortfolio\Pull\PullClaims;
use ClarionApp\ProjectPortfolio\Pull\Puller;
use ClarionApp\ProjectPortfolio\Pull\PullGates;
use ClarionApp\ProjectPortfolio\Pull\PullOutcome;
use ClarionApp\ProjectPortfolio\Pull\PullResultWriter;
use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * One pull of one project on this node, queued only by `PullDispatcher`.
 *
 * It consumes its token with the pull claim (one conditional UPDATE). A
 * claim that does not win clears the token if it is still this job's (the
 * project was busy: the sweep queues it again) and otherwise does nothing
 * (a repeated delivery). After the claim: the database gates, then, while
 * an earlier update is marked interrupted, the consistency check alone
 * (no fetch), then the pull, then its one result write. A project found
 * no longer held here, after the claim or just before the update, gets
 * its lease back and no result.
 *
 * A failure is logged by its class name only and recorded: `pull_failed`
 * before the update began, and what the consistency check finds after
 * (the row's phase says which, not the pull's own memory). An interrupted
 * mark is cleared only once the consistency check found the repository
 * consistent: an attempt that ends before that (stopped by a gate, or a
 * failure) records `interrupted` again, with the mark's from/to.
 * Not retried; the job's own timeout lies above the worst case of one pull.
 * It reads and writes no ambient context.
 */
class PullProjectJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** A pull is not retried; the next interval (or Pull now) tries again. */
    public int $tries = 1;

    /** The worker's own kill: pull_seconds + 30, above the worst case of one pull. */
    public $timeout;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $nodeId,
        public string $projectId,
        public string $token,
    ) {
        $this->timeout = PullSettings::jobTimeout();
    }

    public function handle(): void
    {
        if (NodeIdentity::current() !== $this->nodeId) {
            return;
        }

        $attempt = PullClaims::claim($this->nodeId, $this->projectId, $this->token);
        if ($attempt === null) {
            PullClaims::clearToken($this->nodeId, $this->projectId, $this->token);

            return;
        }

        $puller = null;
        // An earlier interrupted update whose repository this attempt has
        // not (yet) found consistent: [from, to], or null.
        $mark = null;
        try {
            [$gate, $row] = PullGates::check($this->nodeId, $this->projectId, $attempt);
            if ($gate === PullGates::RELEASE) {
                PullClaims::release($this->nodeId, $this->projectId, $attempt);

                return;
            }
            if ($row->pull_interrupted_at !== null) {
                $mark = [$row->pull_update_from, $row->pull_update_to];
            }
            if ($gate === PullGates::STOPPED) {
                $outcome = PullOutcome::of('stopped');
            } else {
                $puller = app()->make(Puller::class, [
                    'nodeId'    => $this->nodeId,
                    'projectId' => $this->projectId,
                    'attemptId' => $attempt,
                    'row'       => $row,
                ]);
                $outcome = $mark !== null ? $puller->checkInterrupted() : null;
                if ($outcome === null) {
                    // Consistent (or never interrupted): the pull may clear the mark.
                    $mark = null;
                    $outcome = $puller->pull();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('project-portfolio: a pull failed', ['exception' => $e::class]);

            $outcome = $this->afterFailure($puller, $attempt);
        }

        if ($outcome->released) {
            PullClaims::release($this->nodeId, $this->projectId, $attempt);

            return;
        }

        if ($mark !== null && $outcome->code !== 'interrupted') {
            // Only a check that finds the repository consistent clears the
            // mark; an attempt that ended before it says interrupted again.
            $outcome = PullOutcome::interrupted($mark[0], $mark[1], branchMoved: false);
        }

        PullResultWriter::write($this->nodeId, $this->projectId, $attempt, $outcome);
    }

    /**
     * The result after a throw: `pull_failed` unless the row says the
     * update began, then what the consistency check finds (interrupted
     * when it cannot tell).
     */
    private function afterFailure(?Puller $puller, string $attempt): PullOutcome
    {
        try {
            $begun = PullResultWriter::updateBegun($this->nodeId, $this->projectId, $attempt);
        } catch (\Throwable) {
            return PullOutcome::of('pull_failed');
        }
        // The claim sets phase `checking` and only the Puller marks the
        // update, so without a Puller the update cannot have begun.
        if ($begun === null || $puller === null) {
            return PullOutcome::of('pull_failed');
        }

        try {
            return $puller->afterFailure($begun['from'], $begun['to']);
        } catch (\Throwable) {
            return PullOutcome::interrupted($begun['from'], $begun['to']);
        }
    }
}
