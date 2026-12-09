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
 * One request at a time per node across both kinds of work, on MariaDB:
 * five projects waiting for their first description and five owing a
 * change note, worked off the database queue by three forked workers
 * while the stand-in takes 2 seconds per answer (and could answer several
 * at once). No two requests overlap, and each piece of work is asked for
 * once.
 */
#[Group('real-db')]
class NoteConcurrencyTest extends RealDatabaseTestCase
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
    public function three_workers_make_one_request_at_a_time_across_descriptions_and_notes_and_each_piece_once(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described before.'));
        $past = Carbon::now('UTC')->subHours(3)->startOfSecond();
        $owed = $this->owedProjects(5, $owner, $past);
        $fresh = $this->checkedProjects(5, $owner);
        $standIn->answer(ModelStandIn::delay(2, 'Written slowly.'));
        $before = count($standIn->requests());
        $runStart = Carbon::now('UTC')->subSecond();

        $this->assertSame('queued', self::sweep());

        $dir = $this->tempDir('note-concurrency');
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
        $work = $this->requestedWork($standIn, $before);
        $this->assertCount(10, $work, 'one request per piece of work');
        $this->assertSame(count($work), count(array_unique(array_map(static fn (array $p): string => implode(' ', $p), $work))), 'no piece asked for twice');
        $sortedFresh = $fresh;
        sort($sortedFresh);
        $sortedOwed = $owed;
        sort($sortedOwed);
        $this->assertSame($sortedFresh, self::idsOf($work, 'description'), 'each new project described once');
        $this->assertSame($sortedOwed, self::idsOf($work, 'note'), 'each owed note asked for once');
        $this->assertSame(5, DB::table('project_portfolio_projects')->whereIn('id', $fresh)->where('description', 'Written slowly.')->count());
        foreach ($owed as $id) {
            $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get();
            $this->assertCount(1, $notes, 'one note per owed project');
            $this->assertSame('Written slowly.', $notes[0]->text);
        }
        $this->assertSame(['description' => 5, 'note' => 5], self::countedByWorkSince($runStart), 'each request counted once, with its kind');
        $this->assertSame('nothing', $this->laneRow()['run_end_reason']);
        $this->assertNoFailedJobs();
    }
}
