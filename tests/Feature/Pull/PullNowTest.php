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
 * Pull now over HTTP, on the database queue worked one job at a time: it
 * queues at once whatever the interval and the back-off, twice gives one
 * job and one pull, and while a pull runs it adds nothing. A Pull now
 * during back-off that ends `busy` keeps the back-off wait. Refused 409
 * with its fixed sentence when the project is paused, missing, plain or
 * switched off, or the node switch is off. Check now makes no fetch and
 * queues no pull.
 */
class PullNowTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const PULL_REFUSALS = [
        'pulling_off_node' => 'Pulling is turned off on this node. It can be turned on under Pulling on the Portfolio settings screen.',
        'pulling_off'      => 'Pulling is switched off for this project on this node. Switch it on to pull.',
        'paused'           => 'This project is paused. Resume it to check it.',
        'missing'          => 'This project\'s directory is missing on this node, so it cannot be pulled.',
        'not_git'          => 'Only git repositories can be pulled.',
    ];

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
    public function pull_now_on_a_project_pulled_5_minutes_ago_is_queued_at_once_and_pulled(): void
    {
        [$dir, $id, $pusher, $pulledAt] = $this->pulledOnce();
        $new = $this->repos->pushCommits($pusher, 2);

        Carbon::setTestNow($pulledAt->copy()->addMinutes(5));
        $response = $this->postPullNow($id);

        $response->assertStatus(202);
        $this->assertSame($id, $response->json('id'), 'the Project resource');
        $this->assertSame('queued', $response->json('pull.state'));
        $this->assertSame('A pull is waiting to start.', $response->json('pull.state_message'));
        $this->assertFalse($response->json('pull.can_pull_now'), 'no second Pull now while queued');
        $jobs = DB::table('jobs')->get();
        $this->assertCount(1, $jobs, 'one job');
        $this->assertSame((string) config('project-portfolio.queue', 'default'), $jobs[0]->queue, 'on the node\'s default queue');
        $this->assertSame(1, $this->queuedPullJobs(), 'a pull job');
        $this->assertNotNull($this->pullColumns($id)['pull_requested_at'], 'the request is recorded');

        $this->workQueueOnce();
        $this->assertSame($new, $this->repos->head($dir), 'pulled 5 minutes after the last pull');
        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame(2, (int) $pull['pull_commits']);
        $this->assertNull($pull['pull_requested_at'], 'the request was taken');
        $this->assertSame($pulledAt->copy()->addMinutes(65)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the interval counts from this start');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function pull_now_twice_gives_one_job_and_then_one_pull(): void
    {
        [$dir, $id, $pusher, $pulledAt] = $this->pulledOnce();
        $new = $this->repos->pushCommits($pusher, 1);
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        Carbon::setTestNow($pulledAt->copy()->addMinutes(5));
        $first = $this->postPullNow($id);
        $second = $this->postPullNow($id);

        $first->assertStatus(202);
        $second->assertStatus(202);
        $this->assertSame('queued', $first->json('pull.state'));
        $this->assertSame('queued', $second->json('pull.state'), 'the second request adds nothing: still the one queued pull');
        $this->assertSame(1, DB::table('jobs')->count(), 'one job');

        // A sweep in the same minute queues nothing more.
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'the sweep adds nothing while the token is present');

        $this->assertSame(1, $this->workUntilEmpty(), 'one job worked');
        $this->assertSame(['fetch'], array_values(array_filter($this->gitSubcommands($dir), static fn (string $s): bool => $s === 'fetch')), 'one fetch');
        $this->assertSame($new, $this->repos->head($dir));
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function pull_now_while_a_pull_runs_answers_pulling_and_adds_no_job(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $new = $this->repos->pushCommits($this->repos->pusher($bare), 1);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->repos->slowFetch($dir, 0.2);

        $seen = new \stdClass();
        $during = $this->afterTheFetchStarts($this->repos, $dir, function () use ($id, $seen): void {
            $jobsBefore = DB::table('jobs')->count();
            $response = $this->postPullNow($id);
            $seen->status = $response->status();
            $seen->state = $response->json('pull.state');
            $seen->canPullNow = $response->json('pull.can_pull_now');
            $seen->added = DB::table('jobs')->count() - $jobsBefore;
        });
        $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertSame(202, $seen->status);
        $this->assertSame('pulling', $seen->state, 'the running pull is the one pull');
        $this->assertFalse($seen->canPullNow);
        $this->assertSame(0, $seen->added, 'no second job');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing left on the queue after the pull');
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($new, $this->repos->head($dir));
        $starts = array_filter($this->repos->slowFetchLog($dir), static fn (string $line): bool => str_starts_with($line, 'start '));
        $this->assertCount(1, $starts, 'one fetch');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function pull_now_ignores_the_back_off_and_its_failure_counts(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->remoteAddress($dir, 'http://127.0.0.1:'.StandInProcess::freePort().'/repo.git');
        $id = $this->addPullRepo($this->repos, $dir);
        $start = $this->firstPull();
        $pull = $this->pullColumns($id);
        $this->assertSame('unreachable', $pull['pull_result'], 'premise: the first pull failed');
        $this->assertSame($start->copy()->addHours(1)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'premise: backing off for an hour');

        $asked = $start->copy()->addMinutes(10);
        Carbon::setTestNow($asked);
        $response = $this->postPullNow($id);
        $response->assertStatus(202);
        $this->assertSame('queued', $response->json('pull.state'));
        $this->assertSame(1, $this->queuedPullJobs(), 'queued at once, during the back-off');
        $this->workQueueOnce();

        $pull = $this->pullColumns($id);
        $this->assertSame('unreachable', $pull['pull_result']);
        $this->assertSame(2, (int) $pull['pull_failures'], 'its failure counts');
        $this->assertSame($asked->copy()->addHours(2)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the next wait counts from this start');
        $shown = $this->shownPull($id);
        $this->assertTrue($shown['backing_off']);
        $this->assertSame($asked->copy()->addHours(2)->toIso8601String(), $shown['next_attempt_at']);
    }

    #[Test]
    public function a_pull_now_during_back_off_that_ends_busy_keeps_the_back_off_time(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->remoteAddress($dir, 'http://127.0.0.1:'.StandInProcess::freePort().'/repo.git');
        $id = $this->addPullRepo($this->repos, $dir);

        // Three failures through the sweep: the wait is then 4 hours.
        $start = $this->firstPull();
        $started = $this->pullAfterMinutes($start, 60);
        $started = $this->pullAfterMinutes($started, 120);
        $pull = $this->pullColumns($id);
        $this->assertSame(3, (int) $pull['pull_failures'], 'premise: three failures');
        $backOff = $started->copy()->addHours(4);
        $this->assertSame($backOff->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'premise: backing off 4 hours');

        // Another git program holds the index when Pull now runs.
        touch($dir.'/.git/index.lock');
        Carbon::setTestNow($started->copy()->addMinutes(10));
        $this->postPullNow($id)->assertStatus(202);
        $this->workQueueOnce();
        unlink($dir.'/.git/index.lock');

        $pull = $this->pullColumns($id);
        $this->assertSame('busy', $pull['pull_result'], 'premise: the Pull now ended busy');
        $this->assertSame(3, (int) $pull['pull_failures'], 'busy does not count');
        $this->assertSame($backOff->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the back-off time is kept, not moved earlier');
    }

    #[Test]
    public function pull_now_is_refused_with_the_apis_sentence(): void
    {
        $bare = $this->repos->bareRemote();

        // Paused.
        $paused = $this->addPullRepo($this->repos, $this->repos->clone($bare, 'paused'));
        $this->actingAs($this->ownerOf($paused))->postJson($this->api('/projects/'.$paused.'/pause'))->assertStatus(200);
        $this->assertPullRefused($paused, 'paused');

        // Missing: the directory is gone and a check has seen it.
        $missingDir = $this->repos->clone($bare, 'missing');
        $missing = $this->addPullRepo($this->repos, $missingDir);
        rename($missingDir, $missingDir.'-away');
        $this->scanAt(null, $missing);
        $this->assertTrue((bool) $this->projectRow($missing)['missing'], 'premise: the project is missing');
        $this->assertPullRefused($missing, 'missing');

        // A plain directory.
        $plainDir = $this->repos->root().'/plain';
        mkdir($plainDir);
        file_put_contents($plainDir.'/notes.txt', "plain\n");
        $plain = $this->addPullRepo($this->repos, $plainDir);
        $this->assertSame('plain', $this->projectRow($plain)['kind'], 'premise: a plain project');
        $this->assertPullRefused($plain, 'not_git');

        // The project's switch off.
        $off = $this->addPullRepo($this->repos, $this->repos->clone($bare, 'off'));
        $this->switchPulling($off, false);
        $this->assertPullRefused($off, 'pulling_off');

        // Switched off and paused: the switch is named first (the refusals' order).
        $this->actingAs($this->ownerOf($off))->postJson($this->api('/projects/'.$off.'/pause'))->assertStatus(200);
        $this->assertPullRefused($off, 'pulling_off');

        // The node switch off is named before everything else.
        config(['project-portfolio.pull_enabled' => false]);
        foreach ([$paused, $missing, $plain, $off] as $id) {
            $this->assertPullRefused($id, 'pulling_off_node');
        }
    }

    #[Test]
    public function check_now_makes_no_fetch_and_queues_no_pull(): void
    {
        [$dir, $id, $pusher, $pulledAt] = $this->pulledOnce();
        $this->repos->pushCommits($pusher, 1);
        $head = $this->repos->head($dir);
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        Carbon::setTestNow($pulledAt->copy()->addMinutes(5));
        $this->actingAs($this->ownerOf($id))->postJson($this->api('/projects/'.$id.'/check'))->assertStatus(202);
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: the check is queued');
        $this->assertSame(0, $this->queuedPullJobs(), 'no pull job');
        $this->workUntilEmpty();

        $this->assertNotSame([], $this->gitLog($dir), 'premise: the check ran git');
        $this->assertNotContains('fetch', $this->gitSubcommands($dir), 'the check makes no fetch');
        $this->assertSame($head, $this->repos->head($dir), 'nothing was pulled');
        $this->assertNull($this->pullColumns($id)['pull_requested_at']);
    }

    // ------------------------------------------------------------------

    /**
     * A clone with one pushed commit waiting, added, checked and pulled
     * once through the sweep and the queue. Returns the directory, the
     * project id, the pusher and the time of the pull.
     *
     * @return array{0: string, 1: string, 2: string, 3: Carbon}
     */
    private function pulledOnce(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dir);
        $at = $this->firstPull();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled once');

        return [$dir, $id, $pusher, $at];
    }

    /** The scheduled attempt $minutes after $from: the sweep at that time, the queue worked. Returns its time. */
    private function pullAfterMinutes(Carbon $from, int $minutes): Carbon
    {
        $at = $from->copy()->addMinutes($minutes);
        Carbon::setTestNow($at);
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'premise: due at '.$at->toDateTimeString());
        $this->workUntilEmpty();

        return $at;
    }

    private function assertPullRefused(string $projectId, string $reason): void
    {
        $jobs = DB::table('jobs')->count();
        $response = $this->postPullNow($projectId);
        $response->assertStatus(409);
        $response->assertExactJson(['reason' => $reason, 'message' => self::PULL_REFUSALS[$reason]]);
        $this->assertSame($jobs, DB::table('jobs')->count(), "the refused Pull now ({$reason}) queued nothing");
        $pull = $this->pullColumns($projectId);
        $this->assertNull($pull['pull_requested_at'], "the refused Pull now ({$reason}) recorded no request");
        $this->assertNull($pull['pull_queued_token']);
    }
}
