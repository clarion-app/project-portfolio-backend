<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * A repeated delivery of description work never makes a second request,
 * and a run is one chain of jobs that no sweep can restart in the middle:
 * a copied queue row, a second delivery, an old job arriving after a new
 * run started each do nothing; an attempt whose worker died lapses with
 * its lease and stays counted; a sweep while a run is live, or between any
 * two of its links, says `busy` and queues nothing.
 *
 * Sequential, on the database queue of the fast suite: every job runs
 * through `queue:work --once`, every sweep through Artisan, every request
 * through llm-client's real one-shot path against a stand-in server.
 */
class RedeliveryTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private const MODEL = 'model-one';

    private ProjectFixtures $fixtures;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->start = Carbon::parse('2026-12-09 12:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS describe_worker_dies');
        } finally {
            $this->stopStandIns();
            Carbon::setTestNow();
            $this->fixtures->cleanup();
            parent::tearDown();
        }
    }

    #[Test]
    public function a_copied_queue_row_of_the_same_job_does_nothing(): void
    {
        [$first, $second] = $this->pending(2);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describe());
        $copy = $this->copyQueuedJob();

        $this->workQueueOnce();
        $this->assertCount(1, $s->requests(), 'the original made its request');
        $this->assertNextJob($copy, 'premise: the copy is next');

        $this->assertWorkingNextChangesNothing($s, 'the copy');
        $this->assertSame(1, DB::table('jobs')->count(), 'only the run\'s next link is left');

        $this->workUntilEmpty();
        $this->assertSame([$first, $second], $this->requestedProjects($s), 'one request per project');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_second_delivery_of_a_job_does_nothing(): void
    {
        $id = $this->pending(1)[0];
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describe());
        // Reserved once before by a worker that never finished it.
        DB::table('jobs')->update(['attempts' => 1]);

        $this->assertWorkingNextChangesNothing($s, 'the second delivery');
        $this->assertSame(0, DB::table('jobs')->count(), 'the second delivery is done with');
        $this->assertNoFailedJobs();
        $this->assertNull($this->projectRow($id)['description']);

        // Its run waits out the lost job, then a new run describes the project.
        $this->assertSame('busy', $this->describe());
        Carbon::setTestNow($this->minute(1)->addSeconds(30 + (int) config('project-portfolio.queued_pending_seconds') + 1));
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests());
        $this->assertNotNull($this->projectRow($id)['description']);
    }

    #[Test]
    public function an_old_job_from_an_earlier_run_does_nothing_in_a_new_run(): void
    {
        config(['project-portfolio.describe_per_run_limit' => 1]);
        [$first, $second] = $this->pending(2);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describe());
        $old = (array) DB::table('jobs')->first();
        $this->workUntilEmpty();
        $this->assertSame([$first], $this->requestedProjects($s), 'premise: the first run made its one request');
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason']);

        // The first run's job arrives again, after the next run started.
        $copy = $this->insertJob($old);
        $this->at(2);
        $this->assertSame('queued', $this->describe());
        $this->assertNextJob($copy, 'premise: the old job is next');

        $this->assertWorkingNextChangesNothing($s, 'the old job');

        $this->workUntilEmpty();
        $this->assertSame([$first, $second], $this->requestedProjects($s), 'the new run\'s own job describes the next project');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_lapsed_attempt_ends_its_run_at_the_next_sweep_and_stays_counted(): void
    {
        config(['project-portfolio.describe_daily_limit' => 2]);
        [$first, $second] = $this->pending(2);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        // The worker dies after its request was sent: nothing it would
        // record after the request ever commits.
        DB::unprepared(
            'CREATE TRIGGER describe_worker_dies BEFORE UPDATE ON project_portfolio_describe_lanes '
            .'WHEN OLD.attempt_id IS NOT NULL AND NEW.attempt_id IS NULL '
            .'BEGIN SELECT RAISE(ABORT, \'the worker died\'); END'
        );
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        DB::unprepared('DROP TRIGGER describe_worker_dies');

        $lapsedRun = $this->lane();
        $this->assertSame([$first], $this->requestedProjects($s), 'premise: the request was sent');
        $this->assertSame($first, $lapsedRun['attempt_project_id'], 'premise: the attempt was never recorded');
        $this->assertNull($this->projectRow($first)['description']);
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->count());

        $this->at(2);
        $this->assertSame('busy', $this->describe(), 'within the attempt\'s lease the run is live');
        $this->assertSame(0, DB::table('jobs')->count());

        Carbon::setTestNow(Carbon::parse($lapsedRun['attempt_until'], 'UTC')->addSecond());
        $this->assertSame('queued', $this->describe(), 'the next sweep after the lease ends the run and starts another');
        $lane = $this->lane();
        $this->assertNotSame($lapsedRun['run_id'], $lane['run_id'], 'a new run');
        $this->assertNull($lane['attempt_id'], 'the lapsed attempt is no longer the lane\'s');
        $this->workUntilEmpty();

        // The project not yet tried goes first; then the lapsed request,
        // still counted, holds the daily limit of 2.
        $this->assertSame([$first, $second], $this->requestedProjects($s));
        $this->assertNotNull($this->projectRow($second)['description']);
        $this->assertSame(2, DB::table('project_portfolio_description_requests')->count(), 'the lapsed request is still counted');
        $this->assertSame('daily_limit', $this->lane()['run_end_reason'], 'it counts towards the daily limit');
        $this->assertNull($this->projectRow($first)['description']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_sweep_while_a_run_is_live_is_busy_and_queues_nothing(): void
    {
        $this->pending(2);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describe());
        $runId = $this->lane()['run_id'];

        $this->at(2);
        $this->assertSame('busy', $this->describe());
        $this->assertSame(1, DB::table('jobs')->count(), 'nothing more queued');
        $this->assertSame($runId, $this->lane()['run_id']);
        $this->assertSame([], $s->requests());
    }

    #[Test]
    public function a_sweep_between_every_link_of_a_run_is_busy_and_the_run_makes_its_twenty(): void
    {
        $this->pending(30);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $minute = 1;
        $this->at($minute);
        $this->assertSame('queued', $this->describe());
        $runId = $this->lane()['run_id'];

        $sweeps = 0;
        $jobs = 0;
        while (DB::table('jobs')->count() > 0) {
            $this->assertLessThan(25, ++$jobs, 'the run ends');
            $this->workQueueOnce();
            if (DB::table('jobs')->count() === 0) {
                break;
            }
            $this->at(++$minute);
            $this->assertSame('busy', $this->describe(), "between link {$jobs} and the next");
            $this->assertSame($runId, $this->lane()['run_id'], 'one run throughout');
            $sweeps++;
        }

        $this->assertSame(19, $sweeps, 'a sweep ran between every two links');
        $this->assertCount(20, $s->requests(), 'exactly 20 in that run');
        $this->assertSame($runId, $this->lane()['run_id']);
        $this->assertSame(20, (int) $this->lane()['run_sent']);
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason']);
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /**
     * $count checked plain projects with a README carrying a unique marker,
     * added one second apart. Returns their ids in the order added.
     *
     * @return list<string>
     */
    private function pending(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            Carbon::setTestNow($this->start->copy()->addSeconds($i));
            $dir = $this->fixtures->plainDir('pending-'.Str::lower(Str::random(10)));
            file_put_contents($dir.'/README.md', 'Marker '.$i.".\n");
            $id = $this->addAndCheck($dir);
            $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: the check found material');
            $ids[] = $id;
        }

        return $ids;
    }

    private function minute(int $minutes): Carbon
    {
        return $this->start->copy()->addMinutes($minutes);
    }

    /** Half a minute into minute $minutes, as a sweep would run. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->minute($minutes)->addSeconds(30));
    }

    /** @return list<string> the project each request the stand-in received was for, in order */
    private function requestedProjects(ModelStandIn $standIn): array
    {
        $ids = DB::table('project_portfolio_locations')->orderBy('created_at')->pluck('project_id')
            ->map(fn ($id) => (string) $id)->all();
        $this->assertNotSame([], $ids, 'premise: projects exist');

        return array_map(function (array $request) use ($ids): string {
            $this->assertSame(1, preg_match('/Marker (\d+)\./', self::requestText($request), $m), 'each request carries one README marker');

            return $ids[(int) $m[1]];
        }, $standIn->requests());
    }

    /** Copy the one queued job into a second queue row. Returns the copy's id. */
    private function copyQueuedJob(): int
    {
        $jobs = DB::table('jobs')->get();
        $this->assertCount(1, $jobs, 'premise: one job queued');

        return $this->insertJob((array) $jobs[0]);
    }

    /** Insert $job (a queue row) again, as a fresh, unreserved row. Returns its id. */
    private function insertJob(array $job): int
    {
        unset($job['id']);
        $job['attempts'] = 0;
        $job['reserved_at'] = null;

        return (int) DB::table('jobs')->insertGetId($job);
    }

    private function assertNextJob(int $id, string $message): void
    {
        $this->assertSame($id, (int) DB::table('jobs')->whereNull('reserved_at')->min('id'), $message);
    }

    /**
     * Work the next queued job and assert it changed nothing: no request,
     * the lane, the ledger, the locations and the projects as before, and
     * no job queued.
     */
    private function assertWorkingNextChangesNothing(ModelStandIn $standIn, string $what): void
    {
        $before = $this->state();
        $requests = count($standIn->requests());
        $jobs = DB::table('jobs')->count();

        $this->workQueueOnce();

        $this->assertCount($requests, $standIn->requests(), "{$what} makes no request");
        $this->assertSame($before, $this->state(), "{$what} changes nothing");
        $this->assertSame($jobs - 1, DB::table('jobs')->count(), "{$what} queues nothing");
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function state(): array
    {
        $rows = static fn (string $table, string $key): array => DB::table($table)->orderBy($key)->get()
            ->map(fn ($row) => (array) $row)->all();

        return [
            'lane'      => $rows('project_portfolio_describe_lanes', 'node_id'),
            'ledger'    => $rows('project_portfolio_description_requests', 'attempt_id'),
            'locations' => $rows('project_portfolio_locations', 'project_id'),
            'projects'  => $rows('project_portfolio_projects', 'id'),
        ];
    }
}
