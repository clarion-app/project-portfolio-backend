<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The per-project switch (over HTTP) and the node switch (configuration)
 * stop pulling: no job and no fetch while off, a queued or running pull
 * stopped before it changes anything, both actions refused while the node
 * switch is off, and switching on again queues at the next due sweep and
 * never by itself. A Pull now request that lost its claim does not
 * survive switching off.
 */
class SwitchTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const OFF_NODE = 'Pulling is turned off on this node. It can be turned on under Pulling on the Portfolio settings screen.';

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
    public function a_project_switched_off_is_never_queued_or_fetched_while_another_on_the_node_is_pulled(): void
    {
        $bare = $this->repos->bareRemote();
        $off = $this->repos->clone($bare, 'off');
        $on = $this->repos->clone($bare, 'on');
        $pusher = $this->repos->pusher($bare);
        $offId = $this->addPullRepo($this->repos, $off);
        $onId = $this->addPullRepo($this->repos, $on);

        $this->switchPulling($offId, false);
        $this->assertFalse((bool) $this->pullColumns($offId)['pull_enabled'], 'the switch is stored on this node\'s row');
        $this->assertSame('off', $this->shownPull($offId)['state']);

        $this->repos->gitLogging($off);
        @unlink($this->repos->gitLoggingLog($off));
        $before = PullSnapshot::take($off);

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        for ($sweep = 1; $sweep <= 5; $sweep++) {
            $new = $this->repos->pushCommits($pusher, 1);
            $this->pullAfter();
            $this->assertSame($new, $this->repos->head($on), "sweep {$sweep}: the other project is pulled");
        }

        $this->assertSame([], $this->gitLog($off, allowEmpty: true), 'no git process ran in the switched-off project');
        PullSnapshot::assertUnchanged($before, 'the switched-off project is unchanged');
        $pull = $this->pullColumns($offId);
        $this->assertNull($pull['pull_result'], 'no result');
        $this->assertNull($pull['pull_queued_token'], 'never queued');
        $this->assertSame('pulled', $this->pullColumns($onId)['pull_result']);
    }

    #[Test]
    public function switched_off_while_queued_the_job_stops_before_the_fetch(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $this->queueFirstPull();
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $before = PullSnapshot::take($dir);

        $this->switchPulling($id, false);
        $this->workUntilEmpty();

        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process ran: no fetch');
        PullSnapshot::assertUnchanged($before);
        $this->assertSame($from, $this->repos->head($dir));
        $pull = $this->pullColumns($id);
        $this->assertNotSame('pulled', $pull['pull_result']);
        $this->assertNull($pull['pull_queued_token'], 'the token is gone');
        $this->assertNull($pull['pull_attempt_id'], 'no lease is left');
        $this->assertSame('off', $this->shownPull($id)['state']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function switched_off_while_the_pull_is_in_its_fetch_it_stops_before_the_update(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $this->repos->slowFetch($dir, 0.2);
        $before = PullSnapshot::take($dir);

        $answer = new \stdClass();
        $during = $this->afterTheFetchStarts($this->repos, $dir, function () use ($id, $answer): void {
            $answer->status = $this->putPulling($id, false)->status();
        });
        $at = $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertSame(200, $answer->status, 'switching off during the fetch is accepted');
        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $pull = $this->pullColumns($id);
        $this->assertSame('stopped', $pull['pull_result']);
        $this->assertSame(self::pullSentence('stopped'), $pull['pull_message']);
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main', 'nothing changed beyond the fetch records');
        $this->assertSame(0, (int) $pull['pull_failures'], 'not a failure');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertSame('off', $this->shownPull($id)['state'], 'the switch wins over the result');
        $this->assertNoFailedJobs();
        $this->assertNotNull($at);
    }

    #[Test]
    public function the_node_switch_turned_off_while_the_pull_is_in_its_fetch_stops_it_before_the_update(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $this->repos->slowFetch($dir, 0.2);
        $before = PullSnapshot::take($dir);

        // The node owner turns pulling off for the node (its configuration)
        // while the fetch runs: the pull changes nothing beyond the fetch
        // records, and no further pull starts.
        $during = $this->afterTheFetchStarts($this->repos, $dir, function (): void {
            config(['project-portfolio.pull_enabled' => false]);
        });
        $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $pull = $this->pullColumns($id);
        $this->assertSame('stopped', $pull['pull_result']);
        $this->assertSame(self::pullSentence('stopped'), $pull['pull_message']);
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main', 'nothing changed beyond the fetch records');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertSame('off_node', $this->shownPull($id)['state']);

        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $this->pullAfter();
        $this->assertSame(0, DB::table('jobs')->count(), 'no further pull is queued');
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process ran');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function with_the_node_switch_off_nothing_is_queued_and_both_actions_are_refused(): void
    {
        $bare = $this->repos->bareRemote();
        $pusher = $this->repos->pusher($bare);
        $ids = [];
        $dirs = [];
        foreach (['one', 'two'] as $name) {
            $dirs[$name] = $this->repos->clone($bare, $name);
            $ids[$name] = $this->addPullRepo($this->repos, $dirs[$name]);
        }
        $this->repos->pushCommits($pusher, 1);
        config(['project-portfolio.pull_enabled' => false]);
        foreach ($dirs as $dir) {
            $this->repos->gitLogging($dir);
            @unlink($this->repos->gitLoggingLog($dir));
        }

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        for ($sweep = 0; $sweep < 5; $sweep++) {
            $this->pullAfter();
            $this->assertSame(0, DB::table('jobs')->count(), 'no job for any project');
        }
        foreach ($dirs as $dir) {
            $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process ran');
        }

        foreach ($ids as $id) {
            foreach ([$this->putPulling($id, true), $this->putPulling($id, false), $this->postPullNow($id)] as $response) {
                $response->assertStatus(409);
                $response->assertExactJson(['reason' => 'pulling_off_node', 'message' => self::OFF_NODE]);
            }
            $this->assertSame(0, DB::table('jobs')->count(), 'the refused Pull now queued nothing');
            $this->assertTrue((bool) $this->pullColumns($id)['pull_enabled'], 'the refused switch changed nothing');

            $pull = $this->shownPull($id);
            $this->assertSame('off_node', $pull['state']);
            $this->assertSame(self::OFF_NODE, $pull['state_message']);
            $this->assertFalse($pull['node_enabled']);
            $this->assertFalse($pull['can_pull_now']);
        }
    }

    #[Test]
    public function switching_on_queues_nothing_by_itself_and_after_more_than_an_interval_the_next_sweep_queues_it(): void
    {
        [$dir, $id] = $this->cloneWithCommitWaiting();
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $this->switchPulling($id, false);

        // More than an interval passes with the switch off.
        $this->pullAfter(61);
        $this->pullAfter(61);
        $this->assertNull($this->pullColumns($id)['pull_result'], 'premise: not pulled while off');

        $this->switchPulling($id, true);
        $this->assertSame(0, DB::table('jobs')->count(), 'switching on queues nothing by itself');
        $this->assertSame('never', $this->shownPull($id)['state']);

        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'the next sweep queues it');
        $this->workUntilEmpty();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertNotNull($dir);
    }

    #[Test]
    public function a_pull_now_that_lost_its_claim_does_not_act_as_a_pull_now_after_switching_off_and_on(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dir);
        $pulledAt = $this->firstPull();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled once');
        $due = Carbon::parse($this->pullColumns($id)['pull_next_at'], 'UTC');
        $this->repos->pushCommits($pusher, 1);

        // Pull now 5 minutes later; a check holds the row when the job runs.
        Carbon::setTestNow($pulledAt->copy()->addMinutes(5));
        $this->postPullNow($id)->assertStatus(202);
        $scanToken = ScanClaims::claim(self::NODE_A, $id);
        $this->assertNotNull($scanToken, 'premise: the check holds the scan claim');
        $this->workQueueOnce();
        $lost = $this->pullColumns($id);
        $this->assertNull($lost['pull_queued_token'], 'premise: the job lost its claim and cleared its token');
        $this->assertNotNull($lost['pull_requested_at'], 'premise: the request was kept');
        ScanClaims::release(self::NODE_A, $id, $scanToken);

        $this->switchPulling($id, false);
        $this->assertNull($this->pullColumns($id)['pull_requested_at'], 'switching off clears the request');

        Carbon::setTestNow($pulledAt->copy()->addMinutes(6));
        $this->pullSweep();
        Carbon::setTestNow($pulledAt->copy()->addMinutes(7));
        $this->pullSweep();
        $this->assertSame(0, DB::table('jobs')->count());

        $this->switchPulling($id, true);
        for ($t = $pulledAt->copy()->addMinutes(8); $t->lessThan($due); $t = $t->copy()->addMinutes(3)) {
            Carbon::setTestNow($t);
            $this->pullSweep();
            $this->assertSame(0, DB::table('jobs')->count(), 'not queued before its due time (at '.$t->toDateTimeString().')');
        }

        Carbon::setTestNow($due);
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'queued at its due time');
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /**
     * A clone with one pushed commit waiting, added and checked. Returns
     * the directory, the project id and its head.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function cloneWithCommitWaiting(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($this->repos->pusher($bare), 1);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id, $this->repos->head($dir)];
    }
}
