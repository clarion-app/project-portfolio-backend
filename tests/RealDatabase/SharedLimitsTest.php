<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\NotesOnTheRealQueue;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * The shared limits under parallel workers and parallel sweeps, on
 * MariaDB, with descriptions and change notes both waiting: three workers
 * never take the node past its daily limit, which counts both kinds; a
 * sweep every 200 ms while three workers work a run of 30 pieces of both
 * kinds only ever says `busy`, so the run is never restarted between its
 * links and makes exactly its 20 requests.
 */
#[Group('real-db')]
class SharedLimitsTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use NotesOnTheRealQueue;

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
        Carbon::setTestNow();
        $this->tearDownDescribing();
        parent::tearDown();
    }

    #[Test]
    public function three_workers_never_take_the_node_past_its_daily_limit_of_both_kinds(): void
    {
        $this->assertReady();
        $this->app['config']->set('project-portfolio.describe_daily_limit', 25);
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described before.'));
        // Built more than a day ago, so its own requests have left the window.
        $owed = $this->owedProjects(7, $owner, Carbon::now('UTC')->subHours(25)->startOfSecond());
        $fresh = $this->checkedProjects(3, $owner);
        $standIn->answer(ModelStandIn::delay(0.3, 'Written.'));
        $before = count($standIn->requests());

        // 20 requests of both kinds counted 23 h 59 min ago.
        $earlier = Carbon::now('UTC')->subHours(23)->subMinutes(59);
        for ($i = 0; $i < 20; $i++) {
            DB::table('project_portfolio_description_requests')->insert([
                'id'         => (string) Str::uuid(),
                'node_id'    => self::NODE_A,
                'attempt_id' => (string) Str::uuid(),
                'project_id' => (string) Str::uuid(),
                'user_id'    => (string) $owner->id,
                'work'       => $i % 2 === 0 ? 'description' : 'note',
                'counted_at' => $earlier,
                'created_at' => $earlier,
            ]);
        }
        $this->assertSame(20, DB::table('project_portfolio_description_requests')->where('counted_at', '>', Carbon::now('UTC')->subDay())->count(), 'premise: 20 in the last 24 hours');

        $this->assertSame('queued', self::sweep());
        $this->workTheRunWith(3);

        $this->assertNoOverlap($standIn);
        $work = $this->requestedWork($standIn, $before);
        $this->assertCount(5, $work, 'five more reach the daily limit of 25');
        $sortedFresh = $fresh;
        sort($sortedFresh);
        $this->assertSame($sortedFresh, self::idsOf($work, 'description'), 'the never-described projects first');
        $this->assertCount(2, self::idsOf($work, 'note'), 'then two notes');
        $this->assertSame(25, DB::table('project_portfolio_description_requests')
            ->where('counted_at', '>', Carbon::now('UTC')->subDay())->count(), 'never more than 25 in 24 hours');
        $this->assertSame(['description' => 13, 'note' => 12], DB::table('project_portfolio_description_requests')
            ->where('counted_at', '>', Carbon::now('UTC')->subDay())
            ->selectRaw('work, count(*) as n')->groupBy('work')->orderBy('work')->pluck('n', 'work')->map(fn ($n) => (int) $n)->all());
        $this->assertSame('daily_limit', $this->laneRow()['run_end_reason']);
        $this->assertSame('daily_limit', self::sweep());
        $this->assertSame(2, DB::table('project_portfolio_change_notes')->whereIn('project_id', $owed)->count(), 'two notes written');
        $this->assertSame(3, DB::table('project_portfolio_projects')->whereIn('id', $fresh)->where('description', 'Written.')->count(), 'three descriptions written');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_sweep_every_200_ms_never_restarts_a_run_of_both_kinds_between_its_links(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described before.'));
        $owed = $this->owedProjects(15, $owner, Carbon::now('UTC')->subHours(3)->startOfSecond());
        $fresh = $this->checkedProjects(15, $owner);
        $standIn->answer(ModelStandIn::delay(0.3, 'Written.'));
        $perRun = (int) config('project-portfolio.describe_per_run_limit');
        $this->assertSame(20, $perRun, 'premise: the default per-run limit');
        $before = count($standIn->requests());
        $runStart = Carbon::now('UTC')->subSecond();

        $this->assertSame('queued', self::sweep());
        $runId = (string) $this->laneRow()['run_id'];

        $dir = $this->tempDir('note-sweep-loop');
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

        // The first run's requests: the 15 never-described projects, then
        // 5 notes; a next run started by the last sweep may have made more.
        $lane = $this->laneRow();
        $work = $this->requestedWork($standIn, $before);
        $counted = array_sum(self::countedByWorkSince($runStart));
        $this->assertCount($counted, $work, 'every request counted once');
        if ($lane['run_id'] === $runId) {
            $this->assertSame('per_run_limit', $lane['run_end_reason']);
            $this->assertSame($perRun, (int) $lane['run_sent']);
            $firstRun = $counted;
        } else {
            $this->assertSame('queued', $last['outcome'], 'only the last sweep started a new run');
            $firstRun = $counted - (int) $lane['run_sent'];
        }
        $this->assertSame($perRun, $firstRun, 'exactly 20 requests in the first run');
        $first = array_slice($work, 0, $perRun);
        $sortedFresh = $fresh;
        sort($sortedFresh);
        $this->assertSame($sortedFresh, self::idsOf($first, 'description'), 'the 15 never-described projects');
        $notes = self::idsOf($first, 'note');
        $this->assertCount(5, $notes, 'and 5 notes');
        $this->assertSame([], array_values(array_diff($notes, $owed)), 'notes of owed projects only');
        $this->assertNoOverlap($standIn);
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /** Fork $workers workers and let them work until the run has ended and the queue is empty. */
    private function workTheRunWith(int $workers): void
    {
        $dir = $this->tempDir('note-limits');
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
