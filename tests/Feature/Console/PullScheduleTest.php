<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The pull sweep's schedule and its first step: one
 * `project-portfolio:pull` event every minute, `withoutOverlapping(2)`, not
 * in the background, next to the unchanged scan and describe events,
 * registered without a query. With no node id, or with pulling switched off
 * for the node, the command exits 0, writes nothing and queues nothing.
 */
class PullScheduleTest extends TestCase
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
    public function the_schedule_runs_the_pull_sweep_every_minute_without_overlapping_and_not_in_the_background(): void
    {
        $queries = [];
        DB::listen(function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });

        $events = $this->app->make(Schedule::class)->events();

        $this->assertSame([], $queries, 'registering the schedule performs no query');

        $pull = $this->eventsFor($events, 'project-portfolio:pull');
        $this->assertCount(1, $pull, 'one project-portfolio:pull event');
        $this->assertSame('* * * * *', $pull[0]->expression, 'every minute');
        $this->assertTrue($pull[0]->withoutOverlapping, 'withoutOverlapping');
        $this->assertSame(2, $pull[0]->expiresAt, 'withoutOverlapping(2)');
        $this->assertFalse($pull[0]->runInBackground, 'not in the background');

        $scan = $this->eventsFor($events, 'project-portfolio:scan');
        $this->assertCount(1, $scan, 'the scan event is unchanged');
        $this->assertSame('* * * * *', $scan[0]->expression);
        $this->assertTrue($scan[0]->withoutOverlapping);
        $this->assertSame(2, $scan[0]->expiresAt);
        $this->assertTrue($scan[0]->runInBackground);

        $describe = $this->eventsFor($events, 'project-portfolio:describe');
        $this->assertCount(1, $describe, 'the describe event is unchanged');
        $this->assertSame('* * * * *', $describe[0]->expression);
        $this->assertTrue($describe[0]->withoutOverlapping);
        $this->assertSame(2, $describe[0]->expiresAt);
        $this->assertFalse($describe[0]->runInBackground);
    }

    #[Test]
    public function the_mutex_window_is_the_configured_one(): void
    {
        config(['project-portfolio.pull_mutex_minutes' => 5]);

        $pull = $this->eventsFor($this->app->make(Schedule::class)->events(), 'project-portfolio:pull');

        $this->assertCount(1, $pull);
        $this->assertSame(5, $pull[0]->expiresAt);
    }

    #[Test]
    public function with_no_node_id_the_sweep_exits_0_writes_nothing_and_queues_nothing(): void
    {
        $id = $this->addedRepo();
        $before = $this->pullColumns($id);

        $this->asNode('');
        $this->assertSame(0, Artisan::call('project-portfolio:pull'), 'exits 0');
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->assertSame(0, Artisan::call('project-portfolio:pull'), 'exits 0');

        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame($before, $this->pullColumns($id), 'nothing written');

        // The same node with its id: the sweep does its work.
        $this->asNode(self::NODE_A);
        $this->pullSweep();
        $this->assertNotNull($this->pullColumns($id)['pull_next_at'], 'with a node id the sweep spreads the first pull');
    }

    #[Test]
    public function with_pulling_off_for_the_node_the_sweep_exits_0_writes_nothing_and_queues_nothing(): void
    {
        $id = $this->addedRepo();
        $before = $this->pullColumns($id);

        config(['project-portfolio.pull_enabled' => 'false']);
        $this->assertSame(0, Artisan::call('project-portfolio:pull'), 'exits 0');
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->assertSame(0, Artisan::call('project-portfolio:pull'), 'exits 0');

        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame($before, $this->pullColumns($id), 'nothing written');

        // Switched on: the sweep does its work.
        config(['project-portfolio.pull_enabled' => true]);
        $this->pullSweep();
        $this->assertNotNull($this->pullColumns($id)['pull_next_at'], 'switched on, the sweep spreads the first pull');
    }

    // ------------------------------------------------------------------

    /** A clone with a pushed commit waiting, added and checked; its project id. */
    private function addedRepo(): string
    {
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $this->repos->pushCommits($this->repos->pusher($remote));

        return $this->addPullRepo($this->repos, $dir);
    }

    /** @return list<\Illuminate\Console\Scheduling\Event> */
    private function eventsFor(array $events, string $command): array
    {
        return array_values(array_filter($events, static fn ($event) => str_contains((string) $event->command, $command)));
    }
}
