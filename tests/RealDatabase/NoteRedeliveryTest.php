<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\NotesOnTheRealQueue;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * Re-delivery of change-note work on the real queue, on MariaDB. The
 * queue hands a reserved note job out again after 1 second while its
 * request takes 4, so a second worker gets the same job while the first
 * is still asking; a duplicated queue row of a note job is taken by a
 * parallel worker at the same moment. Either way each owed note gets one
 * request and one note, the requests never overlap, and nothing reaches
 * failed_jobs.
 */
#[Group('real-db')]
class NoteRedeliveryTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use NotesOnTheRealQueue;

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
        Carbon::setTestNow();
        $this->tearDownDescribing();
        parent::tearDown();
    }

    #[Test]
    public function a_note_job_handed_out_again_during_its_request_makes_no_second_request_or_note(): void
    {
        $this->assertReady();
        [$standIn, $ids, $before, $runStart] = $this->owedNotes();

        $this->assertSame('queued', self::sweep());
        $starts = $this->workTheRun(3);

        $redelivered = array_filter($starts, static fn (array $start): bool => $start['attempts'] > 1);
        $this->assertNotSame([], $redelivered, 'premise: a second worker got a job while its first delivery was asking');

        $this->assertOneNoteEach($standIn, $ids, $before, $runStart);
    }

    #[Test]
    public function a_duplicated_note_job_taken_by_a_parallel_worker_makes_no_second_request_or_note(): void
    {
        $this->assertReady();
        [$standIn, $ids, $before, $runStart] = $this->owedNotes();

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

        $this->assertOneNoteEach($standIn, $ids, $before, $runStart);
    }

    // ------------------------------------------------------------------

    /**
     * Two described projects owing a change note, the stand-in answering
     * in 4 seconds. Returns [stand-in, ids, requests before, run start].
     *
     * @return array{0: ModelStandIn, 1: list<string>, 2: int, 3: Carbon}
     */
    private function owedNotes(): array
    {
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described before.'));
        $ids = $this->owedProjects(2, $owner, Carbon::now('UTC')->subHours(3)->startOfSecond());
        $standIn->answer(ModelStandIn::delay(4, 'Noted once.'));

        return [$standIn, $ids, count($standIn->requests()), Carbon::now('UTC')->subSecond()];
    }

    /**
     * Fork $workers workers and let them work until the run has ended and
     * the queue is empty. Returns every job start they logged.
     *
     * @return list<array{worker: string, job: string, attempts: int}>
     */
    private function workTheRun(int $workers): array
    {
        $dir = $this->tempDir('note-redelivery');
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
    private function assertOneNoteEach(ModelStandIn $standIn, array $ids, int $before, Carbon $runStart): void
    {
        $this->assertNoOverlap($standIn);
        $work = $this->requestedWork($standIn, $before);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame([], self::idsOf($work, 'description'), 'no description request');
        $this->assertSame($sorted, self::idsOf($work, 'note'), 'one note request per project, none twice');
        foreach ($ids as $id) {
            $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get();
            $this->assertCount(1, $notes, 'one note per project');
            $this->assertSame('Noted once.', $notes[0]->text);
        }
        $this->assertSame(['note' => count($ids)], self::countedByWorkSince($runStart), 'one counted request per note');
        $this->assertSame('nothing', $this->laneRow()['run_end_reason']);
        $this->assertNoFailedJobs();
    }
}
