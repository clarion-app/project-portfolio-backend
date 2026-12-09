<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * The limits under parallel workers and parallel sweeps, on MariaDB: two
 * describe sweeps at the same moment start one run; three workers never
 * take the node past its daily limit; a sweep every 200 ms while three
 * workers work a 30-project run only ever says `busy`, so the run is never
 * restarted between links and makes exactly its 20 requests.
 */
#[Group('real-db')]
class DescribeLimitsTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        self::useTheDatabaseQueue($app);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->skippedClass) {
            $this->setUpDescribing();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownDescribing();
        parent::tearDown();
    }

    #[Test]
    public function two_sweeps_at_the_same_moment_start_one_run(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $this->checkedProjects(3, $owner);
        $this->chosenStandIn($owner, ModelStandIn::ok());

        // The node's lane exists (a sweep with descriptions turned off
        // creates it and starts nothing).
        $perRun = config('project-portfolio.describe_per_run_limit');
        $this->app['config']->set('project-portfolio.describe_per_run_limit', 0);
        $this->assertSame('limits_zero', self::sweep());
        $this->app['config']->set('project-portfolio.describe_per_run_limit', $perRun);

        $dir = $this->tempDir('describe-sweeps');
        $pids = [];
        $holding = false;
        try {
            // Another decision holds the lane (as a recording job does), so
            // both sweeps arrive while it is locked and go on the moment it
            // is released: they decide at the same time.
            DB::beginTransaction();
            $holding = true;
            $this->assertNotNull(
                DB::table('project_portfolio_describe_lanes')->where('node_id', self::NODE_A)->lockForUpdate()->first(),
                'premise: the lane exists'
            );
            foreach (['first', 'second'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, static function () use ($dir, $role): string {
                    self::awaitGo($dir, $role);

                    return self::sweep();
                });
            }
            $this->releaseWhenReady($dir, array_keys($pids));
            $this->waitUntil(
                static fn (): bool => (int) DB::selectOne(
                    'SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE ?',
                    ['%project_portfolio_describe_lanes%']
                )->waiting >= 2,
                20,
                'both sweeps wait for the lane'
            );
            DB::commit();
            $holding = false;

            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, array_keys($pids));
            $outcomes = [$this->childResult($dir, 'first')['value'], $this->childResult($dir, 'second')['value']];
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        sort($outcomes);
        $this->assertSame(['busy', 'queued'], $outcomes, 'one sweep starts the run, the other finds it busy');
        $this->assertSame(1, DB::table('jobs')->count(), 'one job queued');
    }

    #[Test]
    public function three_workers_never_take_the_node_past_its_daily_limit(): void
    {
        $this->assertReady();
        $this->app['config']->set('project-portfolio.describe_daily_limit', 25);
        $owner = $this->makeRealUser();
        $this->checkedProjects(10, $owner);
        $standIn = $this->chosenStandIn($owner, ModelStandIn::delay(0.3, 'Described.'));

        // 20 requests counted 23 h 59 min ago.
        $earlier = Carbon::now('UTC')->subHours(23)->subMinutes(59);
        for ($i = 0; $i < 20; $i++) {
            DB::table('project_portfolio_description_requests')->insert([
                'id'         => (string) Str::uuid(),
                'node_id'    => self::NODE_A,
                'attempt_id' => (string) Str::uuid(),
                'project_id' => (string) Str::uuid(),
                'user_id'    => (string) $owner->id,
                'counted_at' => $earlier,
                'created_at' => $earlier,
            ]);
        }

        $this->assertSame('queued', self::sweep());
        $this->workTheRunWith(3);

        $this->assertNoOverlap($standIn);
        $this->assertCount(5, $standIn->requests(), 'five more reach the daily limit of 25');
        $this->assertSame(25, DB::table('project_portfolio_description_requests')
            ->where('counted_at', '>', Carbon::now('UTC')->subDay())->count(), 'never more than 25 in 24 hours');
        $this->assertSame('daily_limit', $this->laneRow()['run_end_reason']);
        $this->assertSame('daily_limit', self::sweep());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_sweep_every_200_ms_never_restarts_a_run_between_its_links(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $this->checkedProjects(30, $owner);
        $standIn = $this->chosenStandIn($owner, ModelStandIn::delay(0.3, 'Described.'));
        $perRun = (int) config('project-portfolio.describe_per_run_limit');
        $this->assertSame(20, $perRun, 'premise: the default per-run limit');

        $this->assertSame('queued', self::sweep());
        $runId = (string) $this->laneRow()['run_id'];

        $dir = $this->tempDir('describe-sweep-loop');
        $pids = [];
        try {
            $pids = $this->forkWorkers($dir, 3);
            // The sweep loop: the lane before each sweep, and what it said.
            $pids['sweeps'] = $this->forkChild($dir, 'sweeps', static function () use ($dir, $runId): int {
                self::awaitGo($dir, 'sweeps');
                $sweeps = 0;
                $deadline = microtime(true) + 80;
                while (!is_file("{$dir}/stop") && microtime(true) < $deadline) {
                    $lane = DB::table('project_portfolio_describe_lanes')->where('node_id', self::NODE_A)->first();
                    if ($lane->run_id !== $runId || $lane->run_ended_at !== null) {
                        break;
                    }
                    self::logLine("{$dir}/sweeps", json_encode(['run_sent' => (int) $lane->run_sent, 'outcome' => self::sweep()]));
                    $sweeps++;
                    usleep(200_000);
                }

                return $sweeps;
            });
            $this->releaseWhenReady($dir, array_keys($pids));
            $this->waitUntil(function () use ($runId): bool {
                $lane = $this->laneRow();

                return $lane['run_id'] !== $runId || $lane['run_ended_at'] !== null;
            }, 70, 'the first run has ended');
            touch("{$dir}/stop");
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, array_keys($pids));
            $sweeps = array_map(static fn (string $line): array => json_decode($line, true), self::readLines("{$dir}/sweeps"));
        } finally {
            touch("{$dir}/stop");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        // Every sweep made while the first run was going said busy; only
        // the last one may have found it just ended and started the next.
        $this->assertGreaterThanOrEqual(5, count($sweeps), 'premise: sweeps ran during the run');
        $last = array_pop($sweeps);
        foreach ($sweeps as $i => $sweep) {
            $this->assertSame('busy', $sweep['outcome'], "sweep {$i} (after {$sweep['run_sent']} requests) found the run busy");
        }
        $this->assertContains($last['outcome'], ['busy', 'queued']);

        // The requests of the first run: all counted, less any the next run made.
        $lane = $this->laneRow();
        $counted = DB::table('project_portfolio_description_requests')->count();
        $firstRun = $lane['run_id'] === $runId ? $counted : $counted - (int) $lane['run_sent'];
        if ($lane['run_id'] === $runId) {
            $this->assertSame('per_run_limit', $lane['run_end_reason']);
            $this->assertSame($perRun, (int) $lane['run_sent']);
        } else {
            $this->assertSame('queued', $last['outcome'], 'only the last sweep started a new run');
        }
        $this->assertSame($perRun, $firstRun, 'exactly 20 requests in the first run');
        $this->assertCount($counted, $standIn->requests());
        $this->assertNoOverlap($standIn);
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /** Fork $workers workers and let them work until the run has ended and the queue is empty. */
    private function workTheRunWith(int $workers): void
    {
        $dir = $this->tempDir('describe-limits');
        $pids = [];
        try {
            $pids = $this->forkWorkers($dir, $workers);
            $this->releaseWhenReady($dir, array_keys($pids));
            $this->waitUntil(
                fn (): bool => $this->laneRow()['run_ended_at'] !== null && DB::table('jobs')->count() === 0,
                70,
                'the run has ended and the queue is empty'
            );
            touch("{$dir}/stop");
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, array_keys($pids));
        } finally {
            touch("{$dir}/stop");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
