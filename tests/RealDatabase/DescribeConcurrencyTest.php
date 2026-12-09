<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * One request at a time per node, on MariaDB: three forked workers work a
 * run of description jobs off the database queue while the stand-in takes
 * 2 seconds per answer (and could answer several at once). No two requests
 * overlap, the run makes one request per pending project up to its limit,
 * and no project is asked about twice.
 */
#[Group('real-db')]
class DescribeConcurrencyTest extends RealDatabaseTestCase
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
    public function three_workers_make_one_request_at_a_time_and_each_project_once(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $owner = $this->makeRealUser();
        $ids = $this->checkedProjects(10, $owner);
        $standIn = $this->chosenStandIn($owner, ModelStandIn::delay(2, 'Described slowly.'));
        $perRun = (int) config('project-portfolio.describe_per_run_limit');

        $this->assertSame('queued', self::sweep());

        $dir = $this->tempDir('describe-concurrency');
        $pids = [];
        try {
            $pids = $this->forkWorkers($dir, 3);
            $this->releaseWhenReady($dir, array_keys($pids));
            $this->waitUntil(
                fn (): bool => $this->laneRow()['run_ended_at'] !== null && DB::table('jobs')->count() === 0,
                70,
                'the run has ended'
            );
            touch("{$dir}/stop");
            $this->waitForChildren($pids);

            $this->assertChildrenOk($dir, array_keys($pids));
            $workers = array_unique(array_column(self::jobStarts($dir), 'worker'));
            $this->assertGreaterThan(1, count($workers), 'premise: more than one worker took jobs of the run');
        } finally {
            touch("{$dir}/stop");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $this->assertNoOverlap($standIn);
        $requested = $this->requestedProjects($standIn);
        $this->assertCount(min(10, $perRun), $requested, 'one request per pending project, up to the per-run limit');
        $this->assertSame(count($requested), count(array_unique($requested)), 'no project asked about twice');
        $this->assertEqualsCanonicalizing($ids, $requested);
        $this->assertSame(10, DB::table('project_portfolio_projects')->where('description', 'Described slowly.')->count());
        $this->assertSame(10, DB::table('project_portfolio_description_requests')->count());
        $this->assertSame('nothing', $this->laneRow()['run_end_reason']);
        $this->assertNoFailedJobs();
    }
}
