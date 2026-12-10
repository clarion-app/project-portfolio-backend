<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A project moved to another directory on the same node keeps its
 * per-project switch, and its pull history (results, failures, the
 * fetched time, the interrupted mark) starts again, because it described
 * the old directory. A project moved to another node starts there with
 * pulling on, whatever the old node's switch was.
 *
 * The history is made by real pulls through the sweep and the queue (a
 * diverged pull, two unreachable fetches, an update stopped at its time
 * limit while git's lock was held), and the move goes through the real
 * move endpoint.
 */
class SameNodeMoveTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const SECRET = 's3cr3tpw';

    /** The pull columns that must start again after a move (pull_failures starts at 0). */
    private const HISTORY_COLUMNS = [
        'pull_next_at',
        'pull_requested_at',
        'pull_queued_token',
        'pull_queued_at',
        'pull_attempt_id',
        'pull_started_at',
        'pull_until',
        'pull_phase',
        'pull_update_from',
        'pull_update_to',
        'pull_result',
        'pull_message',
        'pull_result_at',
        'pull_commits',
        'pull_ahead',
        'pull_behind',
        'pull_fetched_at',
        'pull_remote_key',
        'pull_interrupted_at',
    ];

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        // The update limit is 2 s, for the interrupted history; fetch +
        // update stays within pull_seconds, and the claim outlives the job.
        config([
            'project-portfolio.pull_update_seconds' => 2,
            'project-portfolio.pull_fetch_seconds'  => 40,
            'project-portfolio.pull_seconds'        => 55,
            'project-portfolio.pull_claim_seconds'  => 120,
        ]);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        try {
            Carbon::setTestNow();
            $this->asNode(self::NODE_A);
            $this->stopStandIns();
            $this->repos->cleanup();
            $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function switched_off_then_moved_on_the_same_node_it_stays_off_and_its_history_is_cleared(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare, 'old');
        $newDir = $this->repos->clone($bare, 'new');
        $pusher = $this->repos->pusher($bare);
        $id = $this->addPullRepo($this->repos, $dir);

        // A diverged pull: a local commit, and two pushed to the remote.
        $this->repos->builder()->commit($dir, 'Local work', ['local.txt' => "local\n"]);
        $this->repos->pushCommits($pusher, 2);
        $this->firstPull();
        $diverged = $this->pullColumns($id);
        $this->assertSame('diverged', $diverged['pull_result'], 'premise: diverged');
        $this->assertNotNull($diverged['pull_fetched_at'], 'premise: fetched');

        // Two failures in a row: the remote cannot be reached.
        $this->repos->remoteAddress($dir, 'http://user:'.self::SECRET.'@127.0.0.1:'.StandInProcess::freePort().'/repo.git');
        $this->pullAfter();
        $this->pullAfter();
        $history = $this->pullColumns($id);
        $this->assertSame('unreachable', $history['pull_result'], 'premise: unreachable');
        $this->assertSame(2, (int) $history['pull_failures'], 'premise: two failures');
        $this->assertTrue(Carbon::parse($history['pull_next_at'], 'UTC')->greaterThan(Carbon::now()), 'premise: a back-off wait');
        $this->assertNotNull($history['pull_fetched_at'], 'premise: the fetched time of the diverged pull is kept');
        $this->assertTrue($this->shownPull($id)['backing_off'], 'premise: backing off');

        $this->switchPulling($id, false);
        $this->moveOnThisNode($id, $newDir);

        $pull = $this->pullColumns($id);
        $this->assertSame($newDir, $this->locationRow($id)['path'], 'premise: the new row names the new directory');
        $this->assertFalse((bool) $pull['pull_enabled'], 'the switch stays off');
        $this->assertHistoryCleared($pull);

        $this->repos->gitLogging($newDir);
        @unlink($this->repos->gitLoggingLog($newDir));
        $this->repos->pushCommits($pusher, 1);
        for ($sweep = 1; $sweep <= 3; $sweep++) {
            $this->pullAfter();
            $this->assertSame(0, $this->queuedPullJobs(), "sweep {$sweep}: nothing queued while off");
        }
        $this->assertNotContains('fetch', $this->gitSubcommands($newDir, allowEmpty: true), 'no fetch in the new directory');
        $this->assertNull($this->pullColumns($id)['pull_result'], 'no result');
        $shown = $this->shownPull($id);
        $this->assertSame('off', $shown['state']);
        $this->assertFalse($shown['enabled']);
        $this->assertNull($shown['result']);
        $this->assertNull($shown['fetched_at']);
        $this->assertFalse($shown['backing_off']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function switched_on_with_failures_and_an_interrupted_mark_then_moved_on_the_same_node_it_starts_again_and_is_pulled(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare, 'old');
        $newDir = $this->repos->clone($bare, 'new');
        $pusher = $this->repos->pusher($bare);
        $id = $this->addPullRepo($this->repos, $dir);

        // Two failures in a row: the remote cannot be reached.
        $this->repos->remoteAddress($dir, 'http://user:'.self::SECRET.'@127.0.0.1:'.StandInProcess::freePort().'/repo.git');
        $this->firstPull();
        $this->pullAfter();
        $failed = $this->pullColumns($id);
        $this->assertSame(2, (int) $failed['pull_failures'], 'premise: two failures');

        // The remote is back; the update is stopped at its limit while git's lock is held.
        $this->repos->remoteAddress($dir, $bare);
        $this->repos->pushCommits($pusher, 2, ['README.md' => "pushed\n"]);
        $this->repos->lockOnMerge($dir, 600);
        $at = Carbon::parse($failed['pull_next_at'], 'UTC')->addMinute();
        Carbon::setTestNow($at);
        $this->pullAndWork();
        $history = $this->pullColumns($id);
        $this->assertSame('interrupted', $history['pull_result'], 'premise: interrupted');
        $this->assertNotNull($history['pull_interrupted_at'], 'premise: the interrupted mark');
        $this->assertNotNull($history['pull_update_from'], 'premise: from is kept');
        $this->assertNotNull($history['pull_update_to'], 'premise: to is kept');
        $this->assertNotNull($history['pull_fetched_at'], 'premise: fetched');
        $this->assertSame('interrupted', $this->shownPull($id)['state'], 'premise: shown as interrupted');
        // The lock stays in the old directory; the wrapper is not used again.
        config(['project-portfolio.git_binary' => 'git']);

        $this->moveOnThisNode($id, $newDir);

        $pull = $this->pullColumns($id);
        $this->assertTrue((bool) $pull['pull_enabled'], 'the switch stays on');
        $this->assertHistoryCleared($pull);
        $this->assertSame('never', $this->shownPull($id)['state'], 'no earlier pull state is shown');

        // The move's check, then the sweep seeds the first pull time, and pulls the new directory at it.
        $this->workUntilEmpty();
        $this->pullSweep();
        $due = $this->pullColumns($id)['pull_next_at'];
        $this->assertNotNull($due, 'the sweep seeds the new row');
        Carbon::setTestNow(Carbon::parse($due, 'UTC'));
        $this->pullAndWork();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'the new directory is pulled');
        $this->assertSame($this->repos->head($pusher), $this->repos->head($newDir));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function switched_off_with_a_history_then_moved_to_another_node_it_starts_there_with_pulling_on(): void
    {
        $bare = $this->repos->bareRemote();
        $dirA = $this->repos->clone($bare, 'on-a');
        $dirB = $this->repos->clone($bare, 'on-b');
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dirA);
        $owner = $this->ownerOf($id);
        $this->firstPull();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled on A');
        $this->switchPulling($id, false);

        $this->asNode(self::NODE_B);
        $this->actingAs($owner)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->assertStatus(202);

        $pull = $this->pullColumns($id, self::NODE_B);
        $this->assertTrue((bool) $pull['pull_enabled'], 'B\'s switch is on');
        $this->assertHistoryCleared($pull);
        $this->assertFalse((bool) $this->pullColumns($id, self::NODE_A)['pull_enabled'], 'premise: A\'s leftover row was off');

        $this->workUntilEmpty(); // B's first check
        $this->assertSame('never', $this->shownPull($id)['state']);
        $this->repos->pushCommits($pusher, 1);
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $this->pullAfter();
        $this->assertSame('pulled', $this->pullColumns($id, self::NODE_B)['pull_result'], 'B pulls it');
        $this->assertSame($this->repos->head($pusher), $this->repos->head($dirB));
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /** POST /projects/{id}/move to $path on this node, as the owner; 202. */
    private function moveOnThisNode(string $id, string $path): void
    {
        $response = $this->actingAs($this->ownerOf($id))->post($this->api('/projects/'.$id.'/move'), ['path' => $path]);
        $response->assertStatus(202, $response->getContent());
        $this->assertSame(1, DB::table('project_portfolio_locations')->where('project_id', $id)->count(), 'premise: one row, on this node');
    }

    private function assertHistoryCleared(array $pull): void
    {
        foreach (self::HISTORY_COLUMNS as $column) {
            $this->assertNull($pull[$column], "the new row has no {$column}");
        }
        $this->assertSame(0, (int) $pull['pull_failures'], 'the new row has no failures');
    }
}
