<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * Re-delivery on the real queue, on MariaDB. The queue hands a reserved
 * job out again after 1 second while its request takes 4, so a second
 * worker gets the same job while the first is still asking; a duplicated
 * queue row is taken by a parallel worker at the same moment. Either way
 * each project gets one request, the requests never overlap, and nothing
 * reaches failed_jobs.
 */
#[Group('real-db')]
class DescribeRedeliveryTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        self::useTheDatabaseQueue($app, retryAfter: 1);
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
    public function a_job_handed_out_again_during_its_request_makes_no_second_request(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $ids = $this->checkedProjects(2, $owner);
        $standIn = $this->chosenStandIn($owner, ModelStandIn::delay(4, 'Described once.'));

        $this->assertSame('queued', self::sweep());
        $starts = $this->workTheRun(3);

        $redelivered = array_filter($starts, static fn (array $start): bool => $start['attempts'] > 1);
        $this->assertNotSame([], $redelivered, 'premise: a second worker got a job while its first delivery was asking');

        $this->assertOneRequestEach($standIn, $ids);
    }

    #[Test]
    public function a_duplicated_queue_row_taken_by_a_parallel_worker_makes_no_second_request(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $ids = $this->checkedProjects(2, $owner);
        $standIn = $this->chosenStandIn($owner, ModelStandIn::delay(4, 'Described once.'));

        $this->assertSame('queued', self::sweep());
        $job = (array) DB::table('jobs')->first();
        $original = (string) $job['id'];
        unset($job['id']);
        $copy = (string) DB::table('jobs')->insertGetId($job);

        $starts = $this->workTheRun(2);

        $firstDeliveries = array_filter($starts, static fn (array $start): bool => $start['attempts'] === 1);
        $byJob = array_column($firstDeliveries, 'worker', 'job');
        $this->assertArrayHasKey($original, $byJob, 'premise: the original row was delivered');
        $this->assertArrayHasKey($copy, $byJob, 'premise: the duplicated row was delivered');
        $this->assertNotSame($byJob[$original], $byJob[$copy], 'premise: two workers took the two rows');

        $this->assertOneRequestEach($standIn, $ids);
    }

    // ------------------------------------------------------------------

    /**
     * Fork $workers workers and let them work until the run has ended and
     * the queue is empty. Returns every job start they logged.
     *
     * @return list<array{worker: string, job: string, attempts: int}>
     */
    private function workTheRun(int $workers): array
    {
        $dir = $this->tempDir('describe-redelivery');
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

            return self::jobStarts($dir);
        } finally {
            touch("{$dir}/stop");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    /** @param list<string> $ids */
    private function assertOneRequestEach(ModelStandIn $standIn, array $ids): void
    {
        $this->assertNoOverlap($standIn);
        $requested = $this->requestedProjects($standIn);
        $this->assertSame(count($requested), count(array_unique($requested)), 'no project asked about twice');
        $this->assertEqualsCanonicalizing($ids, $requested, 'one request per project');
        $this->assertSame(count($ids), DB::table('project_portfolio_description_requests')->count(), 'one counted request per project');
        $this->assertSame(count($ids), DB::table('project_portfolio_projects')->where('description', 'Described once.')->count());
        $this->assertSame('nothing', $this->laneRow()['run_end_reason']);
        $this->assertNoFailedJobs();
    }
}
