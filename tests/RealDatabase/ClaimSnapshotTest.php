<?php

namespace Tests\RealDatabase;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * The claim on MariaDB, whose snapshot isolation refuses to change a row
 * that another transaction changed after this one first read (1020,
 * "Record has changed since last read"). The claim reads the day's count
 * and the candidates before it marks the chosen project's location row;
 * the scan writer saves that row after every check. Here a check's save
 * (played by the parent, which holds the row with a changed column) lands
 * while the claim, having read, waits to mark the row.
 *
 * The claim must not fail for that: the request is made and recorded, and
 * nothing is logged. A failed claim leaves its link queued and stalls
 * every model request on the node until the link counts as lost.
 */
#[Group('real-db')]
class ClaimSnapshotTest extends RealDatabaseTestCase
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
    public function a_check_saving_the_chosen_row_while_the_claim_marks_it_does_not_fail_the_claim(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described.'));
        [$id] = $this->checkedProjects(1, $owner);
        $this->assertSame('queued', self::sweep(), 'premise: a run starts for the never-described project');

        $dir = $this->tempDir('claim-snapshot');
        $pids = [];
        $holding = false;
        try {
            // A check's save of the chosen row, not yet committed.
            DB::beginTransaction();
            $holding = true;
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)
                ->update(['last_checked_at' => now()->addSecond()->format('Y-m-d H:i:s')]);

            $pids['worker'] = $this->forkChild($dir, 'worker', static function () use ($dir): bool {
                Event::listen(MessageLogged::class, static function (MessageLogged $event) use ($dir): void {
                    if (in_array($event->level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                        self::logLine("{$dir}/worker.log", $event->level.' '.$event->message.' '.json_encode($event->context));
                    }
                });
                self::workOnce();

                return true;
            });
            $this->waitForClaimWaiting();

            DB::commit();
            $holding = false;
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker']);
            $workerLog = self::readLines("{$dir}/worker.log");
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $this->assertSame([], $workerLog, 'the claim did not fail');
        $this->assertCount(1, $standIn->requests(), 'the request is made');
        $this->assertSame('Described.', DB::table('project_portfolio_projects')->where('id', $id)->value('description'), 'and recorded');
        $this->assertNoFailedJobs();
    }

    /** Wait (bounded) until another session waits to change the location row. */
    private function waitForClaimWaiting(): void
    {
        $deadline = microtime(true) + 20;
        while (true) {
            $waiting = (int) DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND INFO LIKE 'update `project_portfolio_locations`%'"
            )->waiting;
            if ($waiting >= 1) {
                return;
            }
            if (microtime(true) > $deadline) {
                $this->fail('timed out waiting for the claim to wait for the location row; sessions: '
                    .json_encode(DB::select('SELECT ID, COMMAND, STATE, INFO FROM information_schema.PROCESSLIST')));
            }
            usleep(20_000);
        }
    }
}
