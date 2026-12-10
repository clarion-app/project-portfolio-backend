<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\PullsOnTheRealQueue;
use Tests\Support\StandInProcess;

/**
 * A worker killed while its pull updates the branch, on MariaDB. The
 * merge is held by `git-lock-on-merge` (it takes `index.lock`, then
 * waits), the forked worker is sent SIGKILL while its row says
 * `updating`, and the merge is then ended by its own time limit, leaving
 * the lock. Until the lease lapses nothing happens; once it has lapsed
 * (the sweep runs at a simulated time past `pull_until`, so the default
 * lease and the boot guard's inequalities hold) the sweep marks the
 * project `interrupted` with the update's from/to kept. While the
 * repository stays inconsistent its due job only checks: no fetch, no
 * merge, the lock left in place.
 */
#[Group('real-db')]
class PullWorkerKilledTest extends RealDatabaseTestCase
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
            // Short limits that keep the boot guard's inequalities:
            // fetch + update <= pull_seconds, pull_seconds + 40 <= pull_claim_seconds.
            $this->app['config']->set('project-portfolio.pull_fetch_seconds', 5);
            $this->app['config']->set('project-portfolio.pull_update_seconds', 3);
            $this->app['config']->set('project-portfolio.pull_seconds', 8);
            $this->app['config']->set('project-portfolio.pull_claim_seconds', 120);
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
    public function a_worker_killed_while_updating_leaves_the_project_interrupted_and_no_second_pull_starts_while_inconsistent(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        [$dir, $id, $pusher] = $this->pullableProject('killed', $owner);
        $repos = $this->repos();
        $from = $repos->head($dir);
        $new = $repos->pushCommits($pusher, 1);
        $repos->lockOnMerge($dir, 600);
        $repos->timeoutLogging($dir);
        $lock = $dir.'/.git/index.lock';

        $work = $this->tempDir('pull-killed');
        $pids = [];
        try {
            $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
            $pids = $this->forkPullWorkers($work, 1, 90);
            $this->waitUntil(
                fn (): bool => $this->pullRow($id)['pull_phase'] === 'updating' && is_file($lock),
                30,
                'the pull is updating and its merge holds index.lock'
            );
            $during = $this->pullRow($id);

            posix_kill($pids['worker-1'], SIGKILL);
            $this->waitForChildren($pids);
            $pids = [];
            // The merge itself ends at its own limit (3 s, then KILL after 5 more).
            $this->waitUntil(static fn (): bool => StandInProcess::leftOver($dir) === [], 20, 'the merge has ended at its limit');
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
            $this->removeDir($work);
        }

        $this->assertFileExists($lock, 'premise: the stopped merge left its lock');
        $this->assertSame($from, $repos->head($dir), 'premise: the branch was not moved');
        $killed = $this->pullRow($id);
        $this->assertSame($during['pull_attempt_id'], $killed['pull_attempt_id'], 'premise: the dead worker wrote no result');
        $this->assertSame('updating', $killed['pull_phase']);
        $this->assertNull($killed['pull_result']);
        $processesBefore = count($repos->timeoutLog($dir));

        // While the lease is live, the sweep leaves the attempt alone.
        $this->pullSweep();
        $live = $this->pullRow($id);
        $this->assertSame($during['pull_attempt_id'], $live['pull_attempt_id'], 'a live lease is not ended');
        $this->assertNull($live['pull_result'], 'no result while the lease is live');
        $this->assertSame(0, DB::table('jobs')->whereNull('reserved_at')->count(), 'nothing new is queued while the lease is live');
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: only the dead worker\'s reserved job is on the queue');

        // Once the lease has lapsed, the sweep marks it interrupted.
        $lapsed = Carbon::parse($during['pull_until'], 'UTC')->addSecond();
        Carbon::setTestNow($lapsed);
        $this->pullSweep();
        $row = $this->pullRow($id);
        $this->assertSame('interrupted', $row['pull_result']);
        $this->assertSame(
            'The last pull was interrupted while it updated the branch or files. The repository may need your attention; Clarion will not pull it until it is consistent again.',
            $row['pull_message'],
        );
        $this->assertSame($lapsed->format('Y-m-d H:i:s'), Carbon::parse($row['pull_interrupted_at'])->format('Y-m-d H:i:s'), 'interrupted at the sweep');
        $this->assertSame($from, $row['pull_update_from'], 'the update\'s from is kept');
        $this->assertSame($new, $row['pull_update_to'], 'the update\'s to is kept');
        $this->assertNull($row['pull_attempt_id'], 'the attempt is ended');
        $this->assertNull($row['pull_until']);
        $this->assertNull($row['pull_phase']);
        $this->assertSame($lapsed->format('Y-m-d H:i:s'), Carbon::parse($row['next_check_at'])->format('Y-m-d H:i:s'), 'a check is due now');
        $this->assertFileExists($lock, 'the lock is left in place');
        $this->assertSame($from, $repos->head($dir));

        // The dead worker's job, handed out again after retry_after, runs
        // nothing: Laravel fails it for its tries, and the row stays as it is.
        $this->workTheQueueOnce();
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the re-delivered job is gone');
        $failed = DB::table('failed_jobs')->pluck('exception')->map(static fn ($e): string => (string) strtok((string) $e, "\n"))->all();
        $this->assertCount(1, $failed, 'the re-delivery is Laravel\'s one max-attempts row');
        $this->assertStringContainsString('MaxAttemptsExceededException', $failed[0]);
        $this->assertSame($row, $this->pullRow($id), 'the re-delivery changed nothing');
        $processesBefore = count($repos->timeoutLog($dir));

        // At its next due time only the check-only job runs: no fetch, no merge.
        $due = Carbon::parse($row['pull_next_at'], 'UTC')->addMinute();
        $this->assertTrue($due->greaterThan($lapsed), 'premise: the next pull time lies after the lapse');
        Carbon::setTestNow($due);
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'the due job is queued');
        $this->workTheQueueOnce();

        $after = $this->pullRow($id);
        $this->assertSame('interrupted', $after['pull_result'], 'still interrupted: the repository is not consistent');
        $this->assertSame($due->format('Y-m-d H:i:s'), Carbon::parse($after['pull_interrupted_at'])->format('Y-m-d H:i:s'), 'the mark is refreshed');
        $this->assertSame($from, $after['pull_update_from']);
        $this->assertSame($new, $after['pull_update_to']);
        $this->assertNull($after['pull_attempt_id']);
        $since = array_slice($repos->timeoutLog($dir), $processesBefore);
        $this->assertNotSame([], $since, 'premise: the check-only job ran git');
        foreach ($since as $line) {
            $args = explode(' ', (string) preg_replace('/^pid: \d+ args: /', '', $line));
            $sub = self::firstSubcommand(array_slice($args, 3));
            $this->assertNotContains($sub, ['fetch', 'merge'], 'no second pull starts while the repository is inconsistent: '.$line);
        }
        $this->assertFileExists($lock, 'the lock is still left in place');
        $this->assertSame($from, $repos->head($dir));
        $this->assertSame(1, DB::table('failed_jobs')->count(), 'no job failed besides the re-delivery');
    }

    /** The git subcommand in an argv: the first argument after `-c` pairs and options. */
    private static function firstSubcommand(array $args): string
    {
        $skip = false;
        foreach ($args as $arg) {
            if ($skip) {
                $skip = false;
                continue;
            }
            if ($arg === '-c') {
                $skip = true;
                continue;
            }
            if ($arg === '' || str_starts_with($arg, '-')) {
                continue;
            }

            return $arg;
        }

        return '';
    }
}
