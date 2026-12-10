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
 * A pull's result write and the user's own write of the same location
 * row at the same moment, on MariaDB, with a forked queue worker: the
 * user switches pulling off over HTTP while the worker, having read the
 * row for its result, is about to write it. Both writes take effect (the
 * pull's result is recorded, the switch is off, the Pull now request is
 * cleared), the switch-off answers normally, and the worker logs no
 * failure and no snapshot conflict (1020).
 *
 * "About to write" is a listener the worker registers on its own
 * connection: before its result UPDATE of the project's location row it
 * signals the parent and waits for its go; after the go it waits a
 * further WRITE_DELAY seconds, in which the parent sends the switch-off.
 */
#[Group('real-db')]
class PullResultWriteRaceTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use PullsOnTheRealQueue;

    /** Seconds the worker waits, after the go, before its result write runs. */
    private const WRITE_DELAY = 2.0;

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
    public function switching_pulling_off_while_the_result_is_written_keeps_both_writes_and_fails_nothing(): void
    {
        $this->assertReady();
        $this->assertSame(1, (int) DB::selectOne('SELECT @@GLOBAL.innodb_snapshot_isolation AS v')->v, 'premise: innodb_snapshot_isolation is on');
        $owner = $this->makeRealUser();
        [$dir, $id, $pusher] = $this->pullableProject('raced', $owner);
        $new = $this->repos()->pushCommits($pusher, 1);

        $work = $this->tempDir('pull-write-race');
        $pids = [];
        try {
            $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
            $pids = $this->forkPullWorkers($work, 1, 90, 60, 'puller', self::holdBeforeTheResultWrite($work, $id));
            $this->waitUntil(static fn (): bool => is_file("{$work}/at-write"), 30, 'the worker is about to write its result');
            $this->assertNotNull($this->pullRow($id)['pull_attempt_id'], 'premise: the pull still holds its lease');

            touch("{$work}/write-go");
            $response = $this->actingAs($owner)
                ->putJson('/api/clarion-app/project-portfolio/projects/'.$id.'/pulling', ['enabled' => false]);
            $response->assertOk();

            $this->drainPulls(30);
            $this->stopWorkers($work, $pids);
            $pids = [];
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        $this->assertSame(['before', 'executed'], self::writeLines($work), 'premise: the held result write ran once');
        $row = $this->pullRow($id);
        $this->assertSame('pulled', $row['pull_result'], 'the pull\'s result is recorded');
        $this->assertSame($new, $this->repos()->head($dir), 'premise: the pull moved the branch');
        $this->assertFalse((bool) $row['pull_enabled'], 'the switch-off is kept');
        $this->assertNull($row['pull_requested_at'], 'the Pull now request is cleared');
        $this->assertNull($row['pull_attempt_id'], 'the lease is ended');
        $this->assertNull($row['pull_until']);
        $this->assertSame('off', $this->actingAs($owner)
            ->getJson('/api/clarion-app/project-portfolio/projects/'.$id)->json('pull.state'), 'the project shows pulling off');
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    // ------------------------------------------------------------------

    /**
     * For the pull worker: before its result UPDATE of $project's location
     * row (the first one), log "before", write "{$work}/at-write", wait
     * (bounded) for "{$work}/write-go", then WRITE_DELAY seconds more;
     * log "executed" when that UPDATE has run.
     */
    private static function holdBeforeTheResultWrite(string $work, string $project): callable
    {
        return static function () use ($work, $project): void {
            $state = new \stdClass();
            $state->held = false;
            $isResultWrite = static fn (string $query, array $bindings): bool => preg_match('/^update [`"]?project_portfolio_locations[`"]? set [`"]?pull_result[`"]?/i', $query) === 1
                && in_array($project, $bindings, true);
            DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($work, $state, $isResultWrite): void {
                if ($state->held || !$isResultWrite($query, $bindings)) {
                    return;
                }
                $state->held = true;
                self::logLine("{$work}/writes", 'before');
                file_put_contents("{$work}/at-write", '1');
                $deadline = microtime(true) + 30;
                while (!is_file("{$work}/write-go") && microtime(true) < $deadline) {
                    usleep(10_000);
                }
                usleep((int) (self::WRITE_DELAY * 1_000_000));
            });
            DB::listen(static function ($event) use ($work, $isResultWrite): void {
                if ($isResultWrite($event->sql, $event->bindings)) {
                    self::logLine("{$work}/writes", 'executed');
                }
            });
        };
    }

    /** @return list<string> the result-write lines the worker logged */
    private static function writeLines(string $work): array
    {
        return self::readLines("{$work}/writes");
    }
}
