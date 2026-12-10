<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\PullsOnTheRealQueue;

/**
 * One pull per project at a time, on MariaDB, under four forked queue
 * workers while the parent runs the pull sweep every second and asks for
 * Pull now over HTTP, and now and then copies a queued pull job's row (a
 * duplicate delivery of its token): on one project and on ten. The
 * `git-slow-fetch` wrapper times every fetch. No two fetches of one
 * project overlap (never two leases), every fetch belongs to one job run
 * and no token is fetched twice, nothing fails, and no deadlock (1213) or
 * snapshot conflict (1020) is logged.
 *
 * Without Pull now, on a simulated clock the parent moves 20 minutes
 * between sweeps (each round's workers forked at that time), no project's
 * two attempts start less than one pull interval apart.
 */
#[Group('real-db')]
class PullConcurrencyTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use PullsOnTheRealQueue;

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
            $this->setUpPulling();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownPulling();
        $this->tearDownDescribing();
        parent::tearDown();
        $this->assertNoProcessLeft();
    }

    #[Test]
    public function one_project_under_four_workers_the_sweep_and_pull_now_has_one_pull_at_a_time_and_one_fetch_per_token(): void
    {
        $this->assertReady();
        $this->runTheStorm(1, fetchSeconds: 1.5, stormSeconds: 14);
    }

    #[Test]
    public function ten_projects_under_four_workers_the_sweep_and_pull_now_have_one_pull_each_at_a_time_and_one_fetch_per_token(): void
    {
        $this->assertReady();
        $this->runTheStorm(10, fetchSeconds: 1.0, stormSeconds: 16);
    }

    #[Test]
    public function without_pull_now_no_projects_two_attempts_start_less_than_one_interval_apart(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $projects = [];
        foreach (['one', 'two', 'three'] as $name) {
            [$dir, $id] = $this->pullableProject('interval-'.$name, $owner);
            $projects[$id] = $dir;
            $this->repos()->slowFetch($dir, 0.2);
        }

        $start = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($start);
        $this->pullSweep(); // spreads the first pulls over the interval

        $work = $this->tempDir('pull-interval');
        $attempts = array_fill_keys(array_keys($projects), []);
        try {
            for ($round = 1; $round <= 13; $round++) {
                $at = $start->copy()->addMinutes(20 * $round);
                Carbon::setTestNow($at);
                $fetchesBefore = array_map(fn (string $dir): int => count($this->fetchIntervals($dir)), $projects);
                $this->pullSweep();
                if (DB::table('jobs')->count() > 0) {
                    $pids = $this->forkPullWorkers($work, 2, 90, 60, 'round-'.$round);
                    try {
                        $this->drainPulls(30, "round {$round}'s pulls have run");
                    } finally {
                        $this->stopWorkers($work, $pids);
                    }
                }
                foreach ($projects as $id => $dir) {
                    $new = count($this->fetchIntervals($dir)) - $fetchesBefore[$id];
                    $this->assertLessThanOrEqual(1, $new, "round {$round}: at most one attempt of a project");
                    if ($new === 1) {
                        $started = Carbon::parse($this->pullRow($id)['pull_started_at'], 'UTC');
                        $this->assertSame($at->format('Y-m-d H:i:s'), $started->format('Y-m-d H:i:s'), 'premise: the attempt started in this round');
                        $attempts[$id][] = $started;
                    }
                }
            }
            $this->assertNothingWentWrong($work);
        } finally {
            Carbon::setTestNow();
            $this->removeDir($work);
        }

        foreach ($attempts as $id => $starts) {
            $this->assertGreaterThanOrEqual(3, count($starts), 'premise: each project was pulled again and again');
            for ($i = 1, $n = count($starts); $i < $n; $i++) {
                $this->assertGreaterThanOrEqual(
                    60,
                    $starts[$i - 1]->diffInMinutes($starts[$i]),
                    'no two attempts of a project start less than one pull interval apart'
                );
            }
        }
    }

    // ------------------------------------------------------------------

    /**
     * $projects git projects, four workers, and for $stormSeconds the
     * parent's sweep every second, Pull now over HTTP on one project each
     * second (in turn), and every third second (and every second until one was made) a copy of a queued pull
     * job's row. Then the queue is drained and everything is checked.
     */
    private function runTheStorm(int $projects, float $fetchSeconds, float $stormSeconds): void
    {
        $owner = $this->makeRealUser();
        $dirs = [];
        for ($i = 1; $i <= $projects; $i++) {
            [$dir, $id] = $this->pullableProject('storm-'.$i, $owner);
            $dirs[$id] = $dir;
            $this->repos()->slowFetch($dir, $fetchSeconds);
        }
        $ids = array_keys($dirs);

        $work = $this->tempDir('pull-storm');
        $pids = [];
        $copies = 0;
        try {
            $pids = $this->forkPullWorkers($work, 4, 90);
            $end = microtime(true) + $stormSeconds;
            for ($tick = 0; microtime(true) < $end; $tick++) {
                $this->pullSweep();
                $this->assertSame(202, $this->pullNow($ids[$tick % count($ids)], $owner), 'Pull now is answered 202');
                // Every third second, and every second until a copy was made
                // (a queued row is there only until a worker takes it).
                if ($tick % 3 === 2 || $copies === 0) {
                    $copies += $this->copyAQueuedPullJob();
                }
                usleep(1_000_000);
            }
            $this->drainPulls(60);
            $this->stopWorkers($work, $pids);
            $pids = [];
            $this->assertChildrenOk($work, ['worker-1', 'worker-2', 'worker-3', 'worker-4']);
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        $runs = self::pullJobRuns($work);
        $this->assertGreaterThan(0, $copies, 'premise: duplicate rows were queued');
        $fetchedTokens = [];
        $fetches = 0;
        foreach ($dirs as $id => $dir) {
            $intervals = $this->fetchIntervals($dir);
            $fetches += count($intervals);
            $this->assertIntervalsApart($intervals, "the fetches of project {$id} (never two leases)");
            foreach ($intervals as [$start, $finish]) {
                $owners = array_values(array_filter(
                    $runs,
                    static fn (array $run): bool => $run['project'] === $id && $run['start'] <= $start && $run['end'] !== null && $run['end'] >= $finish,
                ));
                $this->assertCount(1, $owners, 'each fetch belongs to exactly one job run');
                $this->assertNotContains($owners[0]['token'], $fetchedTokens, 'one fetch per token');
                $fetchedTokens[] = $owners[0]['token'];
            }
            $row = $this->pullRow($id);
            $this->assertNull($row['pull_queued_token'], 'no token is left');
            $this->assertNull($row['pull_attempt_id'], 'no lease is left');
            $this->assertNotNull($row['pull_result'], 'the project was pulled');
        }
        $this->assertGreaterThanOrEqual(max(3, $projects), $fetches, 'premise: many pulls ran');
        $tokensRunTwice = array_filter(array_count_values(array_column($runs, 'token')), static fn (int $n): bool => $n > 1);
        $this->assertNotSame([], $tokensRunTwice, 'premise: a token was delivered more than once');

        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    /** Copy one queued, unreserved pull job's row, if there is one. Returns 1 when copied. */
    private function copyAQueuedPullJob(): int
    {
        $job = DB::table('jobs')->whereNull('reserved_at')->where('payload', 'like', '%PullProjectJob%')->orderBy('id')->first();
        if ($job === null) {
            return 0;
        }
        $row = (array) $job;
        unset($row['id']);
        DB::table('jobs')->insert($row);

        return 1;
    }
}
