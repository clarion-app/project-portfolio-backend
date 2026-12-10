<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Paused, missing, removed, moved and changed-kind projects, each state
 * reached through the paths that predate pulling: pause and resume over
 * HTTP, a scan that finds the directory gone, a removal over HTTP, a move
 * to another node over HTTP, the holder clean-up of the scan sweep, and a
 * repository whose `.git` is taken away and brought back between scans.
 *
 * - Paused or missing: never queued and never fetched, over several
 *   intervals; once resumed (or the directory is back) it is pulled at
 *   its next due time.
 * - Paused while its fetch runs: the pull stops before the update.
 * - Removed, moved to another node, or dropped by the holder clean-up
 *   while its fetch runs: the result is discarded and nothing is logged
 *   as a failure. The new holder's switch starts on, whatever the old
 *   node's was, and its first pull time is seeded by its own sweep; the
 *   old node queues nothing more.
 * - git → plain → git: the earlier pull result, failures, fetched time
 *   and interrupted mark are not shown afterwards, and the switch is kept.
 */
class StatesTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const PAUSED = 'Not pulled while the project is paused.';

    private const MISSING = 'Not pulled while the directory is missing.';

    private const NEVER = 'Not pulled yet. The first pull is due within the pull interval.';

    private const SECRET = 's3cr3tpw';

    /** The columns a kind change clears; pull_failures is cleared to 0. */
    private const RESULT_COLUMNS = [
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

    /** @var list<string> every message logged, with its context, as text */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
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

    // ---- paused and missing -------------------------------------------

    #[Test]
    public function a_paused_project_is_never_queued_or_fetched_and_once_resumed_is_pulled_at_its_next_due_time(): void
    {
        [$dir, $id, $from, $pusher] = $this->cloneWithCommitWaiting();
        $owner = $this->ownerOf($id);
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep(); // seeds the first pull time
        $this->actingAs($owner)->postJson($this->api('/projects/'.$id.'/pause'))->assertStatus(200);

        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $before = PullSnapshot::take($dir);
        for ($interval = 1; $interval <= 4; $interval++) {
            $this->repos->pushCommits($pusher, 1);
            Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
            $this->pullSweep();
            $this->assertSame(0, $this->queuedPullJobs(), "interval {$interval}: nothing queued while paused");
        }

        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process ran in the paused project');
        PullSnapshot::assertUnchanged($before, 'the paused project is unchanged');
        $this->assertNull($this->pullColumns($id)['pull_result'], 'no result');
        $pull = $this->shownPull($id);
        $this->assertSame('paused', $pull['state']);
        $this->assertSame(self::PAUSED, $pull['state_message']);
        $this->assertFalse($pull['can_pull_now']);

        $this->actingAs($owner)->postJson($this->api('/projects/'.$id.'/resume'))->assertStatus(202);
        $this->workUntilEmpty(); // the resume's check
        $due = Carbon::parse($this->pullColumns($id)['pull_next_at'], 'UTC');
        $this->assertTrue($due->lessThanOrEqualTo(Carbon::now()), 'premise: its due time has passed while it was paused');
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'the next sweep after the resume queues it');
        $this->workUntilEmpty();

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($this->repos->head($pusher), $this->repos->head($dir), 'every waiting commit is pulled');
        $this->assertNotSame($from, $this->repos->head($dir));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_missing_project_is_never_queued_or_fetched_and_once_its_directory_is_back_is_pulled_at_its_next_due_time(): void
    {
        [$dir, $id, , $pusher] = $this->cloneWithCommitWaiting();
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();

        $aside = $dir.'-gone';
        rename($dir, $aside);
        $this->scanAt(null, $id);
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'premise: the scan marked it missing');

        $this->repos->gitLogging($dir);
        $this->repos->gitLogging($aside);
        @unlink($this->repos->gitLoggingLog($dir));
        @unlink($this->repos->gitLoggingLog($aside));
        for ($interval = 1; $interval <= 4; $interval++) {
            $this->repos->pushCommits($pusher, 1);
            Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
            $this->pullSweep();
            $this->assertSame(0, $this->queuedPullJobs(), "interval {$interval}: nothing queued while missing");
            $this->scanAt(Carbon::now('UTC')->addMinute());
            $this->assertTrue((bool) $this->projectRow($id)['missing'], "interval {$interval}: still missing");
        }
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process ran where the directory was');
        $this->assertSame([], $this->gitLog($aside, allowEmpty: true), 'no git process ran in the moved-away directory');
        $this->assertNull($this->pullColumns($id)['pull_result'], 'no result');
        $pull = $this->shownPull($id);
        $this->assertSame('missing', $pull['state']);
        $this->assertSame(self::MISSING, $pull['state_message']);
        $this->assertFalse($pull['can_pull_now']);

        rename($aside, $dir);
        $this->scanAt(null, $id);
        $this->assertFalse((bool) $this->projectRow($id)['missing'], 'premise: found again');
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'the next sweep after it is back queues it');
        $this->workUntilEmpty();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($this->repos->head($pusher), $this->repos->head($dir));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function paused_while_its_fetch_runs_the_pull_stops_before_the_update(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $owner = $this->ownerOf($id);
        $this->repos->slowFetch($dir, 0.2);
        $before = PullSnapshot::take($dir);

        $answer = new \stdClass();
        $during = $this->afterTheFetchStarts($this->repos, $dir, function () use ($id, $owner, $answer): void {
            $answer->status = $this->actingAs($owner)->postJson($this->api('/projects/'.$id.'/pause'))->status();
        });
        $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertSame(200, $answer->status, 'premise: paused during the fetch');
        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $pull = $this->pullColumns($id);
        $this->assertSame('stopped', $pull['pull_result']);
        $this->assertSame(self::pullSentence('stopped'), $pull['pull_message']);
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main', 'nothing changed beyond the fetch records');
        $this->assertSame(0, (int) $pull['pull_failures'], 'not a failure');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertSame('paused', $this->shownPull($id)['state']);
        $this->assertNoFailedJobs();
    }

    // ---- removed, moved, dropped ----------------------------------------

    #[Test]
    public function removed_over_http_while_its_fetch_runs_the_result_is_discarded_and_nothing_is_logged_as_a_failure(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $owner = $this->ownerOf($id);
        $this->repos->slowFetch($dir, 0.2);

        $answer = new \stdClass();
        $during = $this->afterTheFetchStarts($this->repos, $dir, function () use ($id, $owner, $answer): void {
            $answer->status = $this->actingAs($owner)->delete($this->api('/projects/'.$id))->status();
        });
        $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertSame(204, $answer->status, 'premise: removed during the fetch');
        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $this->assertNull($this->locationRow($id, allowEmpty: true), 'no location row, so no pull state');
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        $this->assertNoFailedJobs();
        $this->assertNothingLoggedAsAFailure();

        $fetches = count($this->repos->slowFetchLog($dir));
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->runScan();
        $this->pullAndWork();
        $this->assertSame($fetches, count($this->repos->slowFetchLog($dir)), 'no further fetch after the removal');
    }

    #[Test]
    public function moved_to_another_node_while_its_fetch_runs_the_old_result_is_discarded_the_new_row_starts_on_and_the_old_node_queues_nothing(): void
    {
        $bare = $this->repos->bareRemote();
        $dirA = $this->repos->clone($bare, 'on-a');
        $dirB = $this->repos->clone($bare, 'on-b');
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dirA);
        $owner = $this->ownerOf($id);
        $from = $this->repos->head($dirA);
        $this->repos->slowFetch($dirA, 0.2);

        $this->queueFirstPull();
        $answer = new \stdClass();
        $during = $this->afterTheFetchStarts($this->repos, $dirA, function () use ($id, $owner, $dirB, $answer): void {
            $this->asNode(self::NODE_B);
            try {
                $answer->status = $this->actingAs($owner)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->status();
            } finally {
                $this->asNode(self::NODE_A);
            }
        });
        $this->workQueueOnce(); // the pull job, on A

        $this->assertRanDuringThePull($during);
        $this->assertSame(202, $answer->status, 'premise: moved to B during the fetch');
        $this->assertSame(self::NODE_B, $this->projectRow($id)['node_id'], 'premise: the record names B');
        $this->assertNotSame([], $this->repos->slowFetchLog($dirA), 'premise: A\'s fetch ran');
        $this->assertSame($from, $this->repos->head($dirA), 'A\'s branch did not move');
        $a = $this->pullColumns($id, self::NODE_A, allowEmpty: true);
        if ($a !== null) {
            $this->assertNull($a['pull_result'], 'A\'s result is discarded');
            $this->assertNull($a['pull_attempt_id'], 'A\'s lease is gone');
        }
        $this->assertNoFailedJobs();
        $this->assertNothingLoggedAsAFailure();

        // B's new row: switch on, first pull time not yet seeded.
        $b = $this->pullColumns($id, self::NODE_B);
        $this->assertTrue((bool) $b['pull_enabled'], 'B\'s switch starts on');
        $this->assertNull($b['pull_next_at'], 'B\'s first pull time is seeded by B\'s own sweep');
        foreach (self::RESULT_COLUMNS as $column) {
            $this->assertNull($b[$column], "B's row starts with no {$column}");
        }

        // B checks it (the move's check), and B's sweep seeds its first pull time.
        $this->asNode(self::NODE_B);
        $this->workUntilEmpty();
        $this->pullSweep();
        $this->assertNotNull($this->pullColumns($id, self::NODE_B)['pull_next_at'], 'B\'s sweep seeded it');
        $this->assertSame('never', $this->shownPull($id)['state'], 'B shows no pull yet');
        DB::table('jobs')->delete();

        // A: its pull sweep, once A's leftover row is due and before A's
        // scan sweep drops it, queues nothing (A no longer holds it).
        $this->asNode(self::NODE_A);
        $fetchesOnA = count($this->repos->slowFetchLog($dirA));
        $this->assertNotNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'premise: A\'s leftover row is still there');
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61)->startOfSecond());
        $this->pullSweep();
        $this->assertSame(0, $this->queuedPullJobs(), 'A\'s pull sweep before its scan sweep queues nothing');

        // A: its scan sweep drops the leftover row, and its pull sweeps queue nothing.
        $this->runScan();
        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s leftover row is dropped');
        for ($sweep = 1; $sweep <= 3; $sweep++) {
            $this->pullAfter();
            $this->runScan();
            $this->assertSame(0, $this->queuedPullJobs(), "A's sweep {$sweep} queues nothing");
        }
        $this->assertSame($fetchesOnA, count($this->repos->slowFetchLog($dirA)), 'A makes no further fetch');
    }

    #[Test]
    public function switched_off_on_one_node_then_moved_to_another_the_new_holder_starts_with_pulling_on(): void
    {
        $bare = $this->repos->bareRemote();
        $dirA = $this->repos->clone($bare, 'on-a');
        $dirB = $this->repos->clone($bare, 'on-b');
        $this->repos->pushCommits($this->repos->pusher($bare), 1);
        $id = $this->addPullRepo($this->repos, $dirA);
        $owner = $this->ownerOf($id);
        $this->switchPulling($id, false);
        $this->assertFalse((bool) $this->pullColumns($id)['pull_enabled'], 'premise: off on A');

        $this->asNode(self::NODE_B);
        $this->actingAs($owner)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->assertStatus(202);
        $this->workUntilEmpty(); // B's first check

        $this->assertTrue((bool) $this->pullColumns($id, self::NODE_B)['pull_enabled'], 'B\'s switch is on');
        $pull = $this->shownPull($id);
        $this->assertTrue($pull['enabled']);
        $this->assertSame('never', $pull['state']);

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $this->pullAfter();
        $this->assertSame('pulled', $this->pullColumns($id, self::NODE_B)['pull_result'], 'B pulls it');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function dropped_by_the_holder_clean_up_while_its_fetch_runs_the_result_is_discarded(): void
    {
        $bare = $this->repos->bareRemote();
        $dirA = $this->repos->clone($bare, 'on-a');
        $dirB = $this->repos->clone($bare, 'on-b');
        $this->repos->pushCommits($this->repos->pusher($bare), 1);
        $id = $this->addPullRepo($this->repos, $dirA);
        $owner = $this->ownerOf($id);
        $from = $this->repos->head($dirA);
        $this->repos->slowFetch($dirA, 0.2);

        $this->queueFirstPull();
        $answer = new \stdClass();
        $during = $this->afterTheFetchStarts($this->repos, $dirA, function () use ($id, $owner, $dirB, $answer): void {
            $this->asNode(self::NODE_B);
            try {
                $answer->status = $this->actingAs($owner)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->status();
            } finally {
                $this->asNode(self::NODE_A);
            }
            // A's own scan sweep, while A's pull still runs.
            $this->runScan();
            $answer->rowAfterSweep = $this->locationRow($id, self::NODE_A, allowEmpty: true);
        });
        $this->workQueueOnce(); // the pull job, on A

        $this->assertRanDuringThePull($during);
        $this->assertSame(202, $answer->status, 'premise: moved to B during the fetch');
        $this->assertNull($answer->rowAfterSweep, 'premise: the holder clean-up dropped A\'s row during the pull');
        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'the result brought no row back');
        $this->assertSame($from, $this->repos->head($dirA), 'A\'s branch did not move');
        $this->assertNoFailedJobs();
        $this->assertNothingLoggedAsAFailure();
        $b = $this->pullColumns($id, self::NODE_B);
        $this->assertNull($b['pull_result'], 'nothing reached B\'s row');
        $this->assertTrue((bool) $b['pull_enabled']);
    }

    // ---- kind change --------------------------------------------------

    #[Test]
    public function git_to_plain_to_git_shows_no_earlier_result_failures_or_fetched_time_and_keeps_the_switch(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->firstPull();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled');

        // Two failures in a row, through real unreachable fetches.
        $this->repos->remoteAddress($dir, 'http://user:'.self::SECRET.'@127.0.0.1:'.StandInProcess::freePort().'/repo.git');
        $this->pullAfter();
        $this->pullAfter();
        $history = $this->pullColumns($id);
        $this->assertSame('unreachable', $history['pull_result'], 'premise: the remote could not be reached');
        $this->assertSame(2, (int) $history['pull_failures'], 'premise: two failures');
        $this->assertNotNull($history['pull_fetched_at'], 'premise: a fetched time from the earlier pull');
        $this->assertTrue($this->shownPull($id)['backing_off'], 'premise: backing off');

        $this->throughPlainAndBack($dir, $id);

        $pull = $this->pullColumns($id);
        $this->assertResultCleared($pull);
        $this->assertTrue((bool) $pull['pull_enabled'], 'the switch is kept');
        $shown = $this->shownPull($id);
        $this->assertSame('never', $shown['state'], 'no earlier pull state is shown');
        $this->assertSame(self::NEVER, $shown['state_message']);
        $this->assertNull($shown['result']);
        $this->assertNull($shown['fetched_at']);
        $this->assertFalse($shown['backing_off']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function git_to_plain_to_git_shows_no_earlier_interrupted_mark_and_keeps_a_switch_that_is_off(): void
    {
        config([
            'project-portfolio.pull_update_seconds' => 2,
            'project-portfolio.pull_fetch_seconds'  => 40,
            'project-portfolio.pull_seconds'        => 55,
            'project-portfolio.pull_claim_seconds'  => 120,
        ]);
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($this->repos->pusher($bare), 2, ['README.md' => "pushed\n"]);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->repos->lockOnMerge($dir, 600);
        $this->firstPull();
        $history = $this->pullColumns($id);
        $this->assertSame('interrupted', $history['pull_result'], 'premise: interrupted');
        $this->assertNotNull($history['pull_interrupted_at'], 'premise: the interrupted mark');
        $this->assertNotNull($history['pull_fetched_at'], 'premise: a fetched time');

        // The person clears git's lock, and switches pulling off.
        @unlink($dir.'/.git/index.lock');
        $this->switchPulling($id, false);

        $this->throughPlainAndBack($dir, $id);

        $pull = $this->pullColumns($id);
        $this->assertResultCleared($pull);
        $this->assertFalse((bool) $pull['pull_enabled'], 'the switch stays off');
        $shown = $this->shownPull($id);
        $this->assertSame('off', $shown['state']);
        $this->assertNull($shown['result'], 'no earlier result is shown');
        $this->assertNull($shown['fetched_at']);
        $this->assertNoFailedJobs();

        $this->switchPulling($id, true);
        $this->assertSame('never', $this->shownPull($id)['state'], 'switched on again: not pulled yet');
    }

    // ------------------------------------------------------------------

    /**
     * A clone with one pushed commit waiting, added and checked. Returns
     * the directory, the project id, its head and the pusher.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function cloneWithCommitWaiting(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id, $this->repos->head($dir), $pusher];
    }

    /** `.git` taken away, a scan, `.git` brought back, a scan. */
    private function throughPlainAndBack(string $dir, string $id): void
    {
        $aside = $this->repos->root().'/aside-'.bin2hex(random_bytes(4)).'.git';
        rename($dir.'/.git', $aside);
        $this->scanAt(null, $id);
        $this->assertSame('plain', $this->projectRow($id)['kind'], 'premise: the scan sees a plain directory');
        $this->assertNull($this->shownPull($id), 'a plain directory has no pull object');
        $this->pullAfter();
        $this->assertSame(0, DB::table('jobs')->count(), 'a plain directory is never queued');

        rename($aside, $dir.'/.git');
        $this->scanAt(null, $id);
        $this->assertSame('git', $this->projectRow($id)['kind'], 'premise: the scan sees a repository again');
    }

    private function assertResultCleared(array $pull): void
    {
        foreach (self::RESULT_COLUMNS as $column) {
            $this->assertNull($pull[$column], "{$column} is cleared by the kind change");
        }
        $this->assertNull($pull['pull_update_from'], 'pull_update_from is cleared by the kind change');
        $this->assertNull($pull['pull_update_to'], 'pull_update_to is cleared by the kind change');
        $this->assertSame(0, (int) $pull['pull_failures'], 'the failures are cleared by the kind change');
    }

    private function assertNothingLoggedAsAFailure(): void
    {
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString('a pull failed', $line, 'nothing is logged as a failed pull');
            $this->assertStringNotContainsStringIgnoringCase('error', strtok($line, ' '), 'nothing is logged at error level');
        }
    }
}
