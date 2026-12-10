<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A check and a pull of one project never run together (fast half; the
 * real-engine proof forks workers):
 *
 * - while a pull holds its lease, a queued check job and a scan sweep both
 *   leave the project due, start no git and write no fact; after the pull,
 *   the next scan sweep checks it;
 * - while a check holds the scan claim, the pull job's claim loses: its
 *   token is cleared (a Pull now request is kept), no git starts, and the
 *   next pull sweep queues it again.
 */
class PullVsCheckFastTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function a_check_and_a_scan_during_a_pull_leave_the_project_due_and_run_no_git(): void
    {
        [$dir, $id, $new] = $this->cloneWithPushedCommits();
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        $seen = new \stdClass();
        $during = $this->duringThePull($id, function () use ($dir, $id, $seen): void {
            $seen->location = $this->scanColumns($id);
            $seen->project = $this->projectRow($id);
            $seen->git = count($this->gitLog($dir, allowEmpty: true));

            // A check job a worker takes now, and the scan sweep.
            Bus::dispatchSync(new CheckProjectJob($id));
            $this->runScan();

            $seen->locationAfter = $this->scanColumns($id);
            $seen->projectAfter = $this->projectRow($id);
            $seen->gitAfter = count($this->gitLog($dir, allowEmpty: true));
        });

        // Due for a check (the add's check was 61 minutes ago) and for a pull.
        $at = $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertTrue(Carbon::parse($seen->location['next_check_at'])->lessThanOrEqualTo($at), 'premise: the project was due for a check');
        $this->assertSame($seen->location, $seen->locationAfter, 'the check and the scan left the row as it was: still due, nothing written');
        $this->assertSame($seen->project, $seen->projectAfter, 'no fact was written');
        $this->assertSame($seen->git, $seen->gitAfter, 'neither started a git process');

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: the pull ran to its end');
        $this->assertSame($new, $this->repos->head($dir));

        // After the pull the next sweep checks it.
        $this->scanAt(Carbon::now('UTC'), $id);
    }

    #[Test]
    public function a_live_scan_claim_makes_the_pull_claim_lose_and_the_next_sweep_queues_it_again(): void
    {
        [$dir, $id, $new] = $this->cloneWithPushedCommits();
        $this->queueFirstPull();

        // A check takes the row before a worker takes the pull job.
        $scanToken = ScanClaims::claim(self::NODE_A, $id);
        $this->assertNotNull($scanToken, 'premise: the check holds the scan claim');
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $due = $this->pullColumns($id)['pull_next_at'];

        $this->workQueueOnce();

        $pull = $this->pullColumns($id);
        $this->assertNull($pull['pull_queued_token'], 'the token is cleared');
        $this->assertNull($pull['pull_queued_at']);
        $this->assertNull($pull['pull_attempt_id'], 'the pull never started');
        $this->assertNull($pull['pull_result'], 'no result is written');
        $this->assertSame($due, $pull['pull_next_at'], 'still due');
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process started');
        $this->assertNoFailedJobs();

        // The check ends; the next sweep queues the pull again.
        ScanClaims::release(self::NODE_A, $id, $scanToken);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'queued again');
        $this->assertNotNull($this->pullColumns($id)['pull_queued_token']);
        $this->workUntilEmpty();

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($new, $this->repos->head($dir));
    }

    #[Test]
    public function a_pull_now_request_survives_a_claim_lost_to_a_check(): void
    {
        [, $id] = $this->cloneWithPushedCommits();
        $this->queueFirstPull();
        // The state Pull now leaves: requested, with the one queued token.
        $requested = Carbon::now('UTC')->toDateTimeString();
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)->where('project_id', $id)
            ->update(['pull_requested_at' => $requested]);
        $scanToken = ScanClaims::claim(self::NODE_A, $id);
        $this->assertNotNull($scanToken, 'premise: the check holds the scan claim');

        $this->workQueueOnce();

        $pull = $this->pullColumns($id);
        $this->assertNull($pull['pull_queued_token'], 'the token is cleared');
        $this->assertSame($requested, Carbon::parse($pull['pull_requested_at'])->toDateTimeString(), 'the request is kept');
        $this->assertNull($pull['pull_result']);
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: string} dir, project id, the remote's new head */
    private function cloneWithPushedCommits(): array
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 2);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id, $new];
    }

    /** The scan's columns of this node's row (what a check writes). */
    private function scanColumns(string $id): array
    {
        $row = $this->locationRow($id);

        return array_intersect_key($row, array_flip([
            'next_check_at', 'last_checked_at', 'claim_token', 'claimed_until', 'error_code', 'error_message',
        ]));
    }
}
