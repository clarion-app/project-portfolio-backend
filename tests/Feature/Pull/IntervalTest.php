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
 * The pull interval, driven through the sweep and the queue: a project
 * pulled 20 minutes ago is not queued, at 60 minutes it is; an interval
 * configured below 60 minutes is used as 60; a clock moved back queues
 * nothing early; and projects held back by the per-run bound are taken
 * at the next sweep, the longest waiting first.
 */
class IntervalTest extends TestCase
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
    public function pulled_20_minutes_ago_is_not_queued_and_at_60_minutes_it_is(): void
    {
        [$id, $pusher, $dir] = $this->pulledOnce();
        $started = Carbon::parse($this->pullColumns($id)['pull_started_at'], 'UTC');
        $new = $this->repos->pushCommits($pusher, 1);

        foreach ([20, 45, 59] as $minutes) {
            Carbon::setTestNow($started->copy()->addMinutes($minutes));
            $this->pullSweep();
            $this->assertSame(0, DB::table('jobs')->count(), "pulled {$minutes} minutes ago: not queued");
        }

        Carbon::setTestNow($started->copy()->addMinutes(60));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'pulled 60 minutes ago: queued');
        $this->workUntilEmpty();
        $this->assertSame($new, $this->repos->head($dir), 'and pulled');
        $this->assertSame($started->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($this->pullColumns($id)['pull_started_at'])->toDateTimeString(), 'started when due');
    }

    #[Test]
    public function an_interval_below_60_minutes_is_used_as_60(): void
    {
        config(['project-portfolio.pull_interval_minutes' => 30]);
        [$id, $pusher, $dir] = $this->pulledOnce();
        $started = Carbon::parse($this->pullColumns($id)['pull_started_at'], 'UTC');
        $this->assertSame($started->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($this->pullColumns($id)['pull_next_at'])->toDateTimeString(), 'the next pull is 60 minutes after the start, not 30');
        $new = $this->repos->pushCommits($pusher, 1);

        foreach ([30, 31, 45, 59] as $minutes) {
            Carbon::setTestNow($started->copy()->addMinutes($minutes));
            $this->pullSweep();
            $this->assertSame(0, DB::table('jobs')->count(), "{$minutes} minutes after the start, with 30 configured: not queued");
        }

        Carbon::setTestNow($started->copy()->addMinutes(60));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'queued at 60 minutes');
        $this->workUntilEmpty();
        $this->assertSame($new, $this->repos->head($dir));
    }

    #[Test]
    public function a_clock_moved_back_two_hours_queues_nothing_early(): void
    {
        [$id, $pusher, $dir] = $this->pulledOnce();
        $started = Carbon::parse($this->pullColumns($id)['pull_started_at'], 'UTC');
        $due = $started->copy()->addMinutes(60);
        $new = $this->repos->pushCommits($pusher, 1);

        // The node's clock jumps 2 hours back, then runs on: a sweep every
        // simulated 5 minutes from there up to the due time.
        for ($t = $started->copy()->subHours(2); $t->lessThan($due); $t = $t->copy()->addMinutes(5)) {
            Carbon::setTestNow($t);
            $this->pullSweep();
            $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued before the interval is over (at '.$t->toDateTimeString().')');
        }
        $this->assertSame($due->toDateTimeString(), Carbon::parse($this->pullColumns($id)['pull_next_at'])->toDateTimeString(), 'the due time did not move');

        Carbon::setTestNow($due);
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'queued at the due time');
        $this->workUntilEmpty();
        $this->assertSame($new, $this->repos->head($dir));
    }

    #[Test]
    public function projects_held_back_by_the_per_run_bound_are_taken_at_the_next_sweep_longest_waiting_first(): void
    {
        config(['project-portfolio.pull_per_run' => 1]);
        $bare = $this->repos->bareRemote();
        $ids = [];
        foreach (['one', 'two', 'three'] as $name) {
            $ids[] = $this->addPullRepo($this->repos, $this->repos->clone($bare, $name));
        }
        $this->repos->pushCommits($this->repos->pusher($bare), 1);

        // The seeding sweep spreads their first pulls over the interval.
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $seeded = [];
        foreach ($ids as $id) {
            $seeded[$id] = Carbon::parse($this->pullColumns($id)['pull_next_at'], 'UTC')->getTimestamp();
        }
        $this->assertCount(3, array_unique($seeded), 'premise: three different seeded times');
        asort($seeded);
        $longestWaitingFirst = array_keys($seeded);

        // All three are due; one per sweep is taken.
        $order = [];
        $at = Carbon::now('UTC')->addMinutes(61);
        for ($sweep = 0; $sweep < 3; $sweep++) {
            Carbon::setTestNow($at->copy()->addMinutes($sweep));
            $this->pullSweep();
            $this->assertSame(1, $this->queuedPullJobs(), 'one pull per sweep (pull_per_run = 1)');
            $queued = DB::table('project_portfolio_locations')->whereNotNull('pull_queued_token')->pluck('project_id')->all();
            $this->assertCount(1, $queued);
            $order[] = (string) $queued[0];
            $this->workUntilEmpty();
        }

        $this->assertSame($longestWaitingFirst, $order, 'the held-back projects are taken longest waiting first');
        foreach ($ids as $id) {
            $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        }
    }

    // ------------------------------------------------------------------

    /**
     * A clone with one pushed commit waiting, added, checked and pulled
     * once through the sweep and the queue. Returns the project id, the
     * pusher and the clone.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function pulledOnce(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $first = $this->repos->pushCommits($pusher, 1);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->firstPull();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: the first pull ran');
        $this->assertSame($first, $this->repos->head($dir));

        return [$id, $pusher, $dir];
    }
}
