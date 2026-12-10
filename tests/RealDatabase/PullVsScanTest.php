<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\PullsOnTheRealQueue;

/**
 * A check and a pull of the same project never run at the same time, on
 * MariaDB. The scan sweep runs in one forked process and the pull job in
 * a forked queue worker, both on the same due project, with git slowed
 * by `git-timed` (the pull's fetch and the scan's status each wait 3
 * seconds, and every git process's start and end is logged with whose it
 * is). Whichever starts first, the other's git starts only after the
 * first one's last git process has ended, and both finish: the scan after
 * the pull, or the pull after the check gave its claim back.
 */
#[Group('real-db')]
class PullVsScanTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use PullsOnTheRealQueue;

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    /** The project's last check time before the test's own check. */
    private string $checkedBefore = '';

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
    public function a_scan_sweep_started_while_the_pull_fetches_checks_the_project_only_after_the_pull(): void
    {
        $this->assertReady();
        [$owner, $dir, $id, $new] = $this->dueProject('pull-first');

        $work = $this->tempDir('pull-vs-scan');
        $pids = [];
        try {
            $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
            $pids = $this->forkPullWorkers($work, 1, 90);
            $this->waitUntil(fn (): bool => $this->started($dir, 'pull', 'fetch'), 20, 'the pull\'s fetch has started');
            $pids['scan'] = $this->forkScan($work, $dir);
            $this->waitUntil(fn (): bool => $this->childResult($work, 'scan') !== null, 60, 'the scan has checked the project');
            $this->drainPulls(30);
            $this->stopWorkers($work, $pids);
            $pids = [];

            $this->assertChildrenOk($work, ['worker-1', 'scan']);
            $scanRuns = array_map('floatval', self::readLines("{$work}/scan-runs"));
            [$pull, $scan] = $this->spans($dir);
            $this->assertLessThan($pull[1], $scanRuns[0], 'premise: the scan sweep ran while the pull held the project');
            $this->assertGreaterThanOrEqual($pull[1], $scan[0], 'the check\'s git starts only after the pull\'s git has ended');
            $this->assertBothFinished($id, $dir, $new);
            $this->assertNothingWentWrong($work);
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
            $this->removeDir($work);
        }
    }

    #[Test]
    public function a_pull_asked_for_while_the_check_runs_pulls_only_after_the_check(): void
    {
        $this->assertReady();
        [$owner, $dir, $id, $new] = $this->dueProject('scan-first');

        $work = $this->tempDir('pull-vs-scan');
        $pids = [];
        try {
            $pids['scan'] = $this->forkScan($work, $dir);
            $this->releaseWhenReady($work, ['scan']);
            $this->waitUntil(fn (): bool => $this->started($dir, 'scan', 'status'), 20, 'the check\'s status has started');
            $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
            $pids += $this->forkPullWorkers($work, 1, 90);

            // The sweep goes on every half second, as the scheduler would
            // every minute, until the pull has a result.
            $deadline = microtime(true) + 40;
            while ($this->pullRow($id)['pull_result'] === null) {
                $this->assertLessThan($deadline, microtime(true), 'the pull has a result within 40 s');
                $this->pullSweep();
                usleep(500_000);
            }
            $this->drainPulls(30);
            $this->stopWorkers($work, $pids);
            $pids = [];

            $this->assertChildrenOk($work, ['worker-1', 'scan']);
            [$pull, $scan] = $this->spans($dir);
            $runs = self::pullJobRuns($work);
            $this->assertNotSame([], $runs, 'premise: pull jobs ran');
            $this->assertLessThan($scan[1], $runs[0]['start'], 'premise: a pull job ran while the check held the project');
            $this->assertGreaterThanOrEqual($scan[1], $pull[0], 'the pull\'s git starts only after the check\'s git has ended');
            $this->assertBothFinished($id, $dir, $new);
            $this->assertNothingWentWrong($work);
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
            $this->removeDir($work);
        }
    }

    // ------------------------------------------------------------------

    /**
     * A checked git project with a commit waiting on its remote, its
     * check due now, and git-timed slowing the pull's fetch and the
     * check's status. Returns [owner, dir, id, the remote's new head].
     *
     * @return array{0: \ClarionApp\Backend\Models\User, 1: string, 2: string, 3: string}
     */
    private function dueProject(string $name): array
    {
        $owner = $this->makeRealUser();
        [$dir, $id, $pusher] = $this->pullableProject($name, $owner);
        $new = $this->repos()->pushCommits($pusher, 1);
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute(), 'claim_token' => null, 'claimed_until' => null]);
        $this->repos()->timed($dir, 3, ['fetch', 'status']);
        $this->checkedBefore = (string) $this->pullRow($id)['last_checked_at'];

        return [$owner, $dir, $id, $new];
    }

    /**
     * Fork a process that runs `project-portfolio:scan` again and again
     * (after the go), logging each run's start to "{$work}/scan-runs",
     * until a check of $dir has run its git, or 40 s pass.
     */
    private function forkScan(string $work, string $dir): int
    {
        return $this->forkChild($work, 'scan', function () use ($work, $dir): int {
            self::awaitGo($work, 'scan');
            $deadline = microtime(true) + 40;
            for ($runs = 1; microtime(true) < $deadline; $runs++) {
                self::logLine("{$work}/scan-runs", (string) microtime(true));
                Artisan::call('project-portfolio:scan');
                foreach ($this->repos()->timedLog($dir) as $process) {
                    if ($process['who'] === 'scan' && $process['end'] !== null) {
                        return $runs;
                    }
                }
                usleep(200_000);
            }

            throw new \RuntimeException('no check ran within 40 s');
        });
    }

    /** Whether git-timed logged a $who process of $sub in $dir. */
    private function started(string $dir, string $who, string $sub): bool
    {
        foreach ($this->repos()->timedLog($dir) as $process) {
            if ($process['who'] === $who && $process['sub'] === $sub) {
                return true;
            }
        }

        return false;
    }

    /**
     * The time each side's git ran in $dir: [pull [first start, last
     * end], scan [first start, last end]]. Both must have run, and every
     * process must have ended.
     *
     * @return array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}
     */
    private function spans(string $dir): array
    {
        $spans = [];
        foreach ($this->repos()->timedLog($dir) as $process) {
            $this->assertNotNull($process['end'], "every git process ended ({$process['who']} {$process['sub']})");
            $who = $process['who'];
            $spans[$who] = isset($spans[$who])
                ? [min($spans[$who][0], $process['start']), max($spans[$who][1], (float) $process['end'])]
                : [$process['start'], (float) $process['end']];
        }
        $this->assertArrayHasKey('pull', $spans, 'the pull ran git');
        $this->assertArrayHasKey('scan', $spans, 'the check ran git');

        return [$spans['pull'], $spans['scan']];
    }

    private function assertBothFinished(string $id, string $dir, string $new): void
    {
        $row = $this->pullRow($id);
        $this->assertSame('pulled', $row['pull_result'], 'the pull finished');
        $this->assertSame($new, $this->repos()->head($dir));
        $this->assertNull($row['pull_attempt_id']);
        $this->assertNull($row['claim_token'], 'the check gave its claim back');
        $this->assertNull($row['claimed_until']);
        $this->assertNotSame($this->checkedBefore, (string) $row['last_checked_at'], 'the check finished');
    }
}
