<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\PullsOnTheRealQueue;

/**
 * Re-delivery of a pull job on the real queue, on MariaDB. The queue
 * hands a reserved job out again after 5 seconds (`retry_after`, below
 * the job's own time limit, as a node may be configured) while the fetch
 * takes 8, so a second worker gets the same job while the first still
 * fetches; a duplicated queue row of the job (the same token) is taken by
 * a parallel worker at the same moment, or by the same worker after the
 * first run has ended. Each time there is one fetch and one result, and
 * the only failed job is Laravel's max-attempts row of the re-delivery.
 */
#[Group('real-db')]
class PullRedeliveryTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use PullsOnTheRealQueue;

    private const RETRY_AFTER = 5;

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        self::useTheDatabaseQueue($app, retryAfter: self::RETRY_AFTER);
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
    public function a_pull_job_handed_out_again_while_it_fetches_makes_no_second_fetch_and_the_first_records_its_result(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        [$dir, $id, $pusher] = $this->pullableProject('redelivered', $owner);
        $new = $this->repos()->pushCommits($pusher, 1);
        $this->repos()->slowFetch($dir, 8);

        $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
        $work = $this->workPulls(2, 45);

        $runs = self::pullJobRuns($work);
        $this->assertCount(2, $runs, 'premise: the job was delivered twice');
        $this->assertSame($runs[0]['job'], $runs[1]['job'], 'premise: the same queue row');
        $this->assertSame([1, 2], array_column($runs, 'attempts'), 'premise: the second delivery is the re-delivery');
        $this->assertNotSame($runs[0]['worker'], $runs[1]['worker'], 'premise: two workers took it');
        $this->assertLessThan($runs[0]['end'], $runs[1]['start'], 'premise: handed out again while the first delivery still ran');

        $this->assertCount(1, $this->fetchIntervals($dir), 'the second delivery runs nothing: one fetch');
        $this->assertPulled($id, $dir, $new);
        $this->assertNothingWentWrong($work, redeliveryAllowed: true);
        $this->assertSame(1, DB::table('failed_jobs')->count(), 'the re-delivery is Laravel\'s one max-attempts row');
        $this->removeDir($work);
    }

    #[Test]
    public function a_duplicated_pull_job_taken_by_a_parallel_worker_makes_no_second_fetch(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        [$dir, $id, $pusher] = $this->pullableProject('duplicated', $owner);
        $new = $this->repos()->pushCommits($pusher, 1);
        $this->repos()->slowFetch($dir, 3);

        $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
        [$original, $copy] = $this->duplicateTheQueuedJob();
        $work = $this->workPulls(2, 30);

        $runs = self::pullJobRuns($work);
        $byJob = array_column($runs, 'worker', 'job');
        $this->assertCount(2, $runs, 'premise: both rows were delivered once');
        $this->assertArrayHasKey($original, $byJob);
        $this->assertArrayHasKey($copy, $byJob);
        $this->assertNotSame($byJob[$original], $byJob[$copy], 'premise: two workers took the two rows');
        $this->assertSame($runs[0]['token'], $runs[1]['token'], 'premise: one token');
        $this->assertLessThan(max($runs[0]['end'], $runs[1]['end']), max($runs[0]['start'], $runs[1]['start']), 'premise: the two ran at the same time');

        $this->assertCount(1, $this->fetchIntervals($dir), 'one fetch for the one token');
        $this->assertPulled($id, $dir, $new);
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    #[Test]
    public function a_duplicated_pull_job_taken_after_the_first_has_ended_makes_no_second_fetch(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        [$dir, $id, $pusher] = $this->pullableProject('after', $owner);
        $new = $this->repos()->pushCommits($pusher, 1);
        $this->repos()->slowFetch($dir, 1);

        $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
        [$original, $copy] = $this->duplicateTheQueuedJob();
        $work = $this->workPulls(1, 30);

        $runs = self::pullJobRuns($work);
        $this->assertSame([$original, $copy], array_column($runs, 'job'), 'premise: one worker took the original, then the copy');
        $this->assertGreaterThanOrEqual($runs[0]['end'], $runs[1]['start'], 'premise: the copy ran after the first run ended');

        $this->assertCount(1, $this->fetchIntervals($dir), 'the copy runs nothing: one fetch');
        $this->assertPulled($id, $dir, $new);
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    // ------------------------------------------------------------------

    /**
     * Copy the one queued pull job's row (the same payload and token).
     * Returns [original id, copy id].
     *
     * @return array{0: string, 1: string}
     */
    private function duplicateTheQueuedJob(): array
    {
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: one pull job is queued');
        $job = (array) DB::table('jobs')->first();
        $original = (string) $job['id'];
        unset($job['id']);

        return [$original, (string) DB::table('jobs')->insertGetId($job)];
    }

    /** Fork $workers workers, wait until every pull has run, stop them. Returns the work directory. */
    private function workPulls(int $workers, float $seconds): string
    {
        $work = $this->tempDir('pull-redelivery');
        $pids = [];
        try {
            $pids = $this->forkPullWorkers($work, $workers, self::RETRY_AFTER);
            $this->drainPulls($seconds);
            $this->stopWorkers($work, $pids);
            $pids = [];
            $this->assertChildrenOk($work, array_map(static fn (int $i): string => 'worker-'.$i, range(1, $workers)));
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        return $work;
    }

    private function assertPulled(string $id, string $dir, string $new): void
    {
        $row = $this->pullRow($id);
        $this->assertSame('pulled', $row['pull_result'], 'the first delivery records its result');
        $this->assertSame('Pulled 1 commit(s) from its upstream.', $row['pull_message']);
        $this->assertSame($new, $this->repos()->head($dir));
        $this->assertNull($row['pull_attempt_id']);
        $this->assertNull($row['pull_queued_token']);
        $this->assertNull($row['pull_requested_at']);
    }
}
