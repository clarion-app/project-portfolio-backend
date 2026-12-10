<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\PullsOnTheRealQueue;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * A pull and a description or change-note request never work on the same
 * project at once, on MariaDB, with forked queue workers:
 *
 * - a live note attempt makes the pull claim lose (no fetch, token
 *   cleared, Pull now request kept); the project is pulled after it;
 * - a live pull lease makes the describe run take another project, and
 *   the pulled one is described after the pull;
 * - a pull claim committed between the run's candidate read and its mark
 *   of that project (the forked describe worker is held just before the
 *   mark while the parent's pull worker claims) makes MariaDB refuse the
 *   mark (1020); the claim is tried again with fresh candidates and takes
 *   another project;
 * - when every candidate is taken that way, the run ends `nothing` within
 *   the combined bound (at most 3 x 3 tries), nothing is logged as a
 *   failed model attempt, and the next run starts normally;
 * - the parent holds the location row changed in an open transaction
 *   while the forked mark waits for it, then commits: the mark's 1020 is
 *   retried and the project is described at once (no stall until the
 *   queued link counts as lost).
 *
 * "Just before the mark" is a listener the describe worker registers on
 * its own connection: before the run's attempt UPDATE of a chosen
 * project's location row it signals the parent and waits for its go.
 */
#[Group('real-db')]
class PullVsAnalysisTest extends RealDatabaseTestCase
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
    public function a_live_note_attempt_makes_the_pull_claim_lose_and_the_project_is_pulled_after_it(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described before.'));
        $past = Carbon::now('UTC')->subHours(3)->startOfSecond();
        try {
            Carbon::setTestNow($past);
            [$dir, $id, $pusher] = $this->describedProject('noted', $owner);
            file_put_contents($dir.'/notes.txt', "uncommitted\n");
            Carbon::setTestNow($past->copy()->addMinutes(20));
            $this->assertSame(0, Artisan::call('project-portfolio:scan'));
            $this->assertNotNull($this->pullRow($id)['note_owed_since'], 'premise: a change note is owed');
        } finally {
            Carbon::setTestNow();
        }
        $new = $this->repos()->pushCommits($pusher, 1);
        $this->repos()->slowFetch($dir, 0.5);
        $standIn->answer(ModelStandIn::delay(5, 'A note.'));
        $requestsBefore = count($standIn->requests());

        $work = $this->tempDir('pull-vs-note');
        $pids = [];
        try {
            $pids = $this->forkPullWorkers($work, 2, 90);
            $this->assertSame('queued', self::sweep(), 'premise: the note run starts');
            $this->waitUntil(fn (): bool => $this->pullRow($id)['note_attempt_id'] !== null, 20, 'the note attempt is live');

            $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
            $this->waitUntil(fn (): bool => $this->endedPullRuns($work, $id) >= 1, 20, 'the pull job has run');
            $during = $this->pullRow($id);
            $this->assertNotNull($during['note_attempt_id'], 'premise: the note attempt was still live');
            $this->assertSame([], $this->fetchIntervals($dir), 'no fetch while the note attempt was live');
            $this->assertNull($during['pull_result'], 'no result');
            $this->assertNull($during['pull_attempt_id'], 'the claim lost');
            $this->assertNull($during['pull_queued_token'], 'the token is cleared');
            $this->assertNotNull($during['pull_requested_at'], 'the Pull now request is kept');

            $this->waitUntil(fn (): bool => $this->pullRow($id)['note_attempt_id'] === null, 30, 'the note attempt is over');
            $deadline = microtime(true) + 30;
            while ($this->pullRow($id)['pull_result'] === null) {
                $this->assertLessThan($deadline, microtime(true), 'the pull has a result within 30 s');
                $this->pullSweep();
                usleep(300_000);
            }
            $this->drainPulls(30);
            $this->stopWorkers($work, $pids);
            $pids = [];
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        $this->assertSame('pulled', $this->pullRow($id)['pull_result']);
        $this->assertSame($new, $this->repos()->head($dir));
        $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get();
        $this->assertCount(1, $notes, 'the note is written');
        $requests = array_slice($standIn->requests(), $requestsBefore);
        $this->assertCount(1, $requests, 'one note request');
        $fetches = $this->fetchIntervals($dir);
        $this->assertCount(1, $fetches, 'one fetch');
        $this->assertGreaterThanOrEqual((float) $requests[0]['ended_at'], $fetches[0][0], 'the fetch started after the note request ended');
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    #[Test]
    public function a_live_pull_lease_makes_the_describe_run_take_another_project_and_the_pulled_one_is_described_after(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described.'));
        [$dir, $pulled, $pusher] = $this->markedProject('leased', $owner);
        [, $other] = $this->markedProject('other', $owner);
        $new = $this->repos()->pushCommits($pusher, 1);
        $this->repos()->slowFetch($dir, 6);

        $work = $this->tempDir('pull-vs-describe');
        $pids = [];
        try {
            $pids = $this->forkPullWorkers($work, 2, 90);
            $this->assertSame(202, $this->pullNow($pulled, $owner), 'premise: Pull now is accepted');
            $this->waitUntil(fn (): bool => $this->fetchIntervals($dir) !== [], 20, 'the pull\'s fetch has started');

            $this->assertSame('queued', self::sweep(), 'premise: the describe run starts');
            $this->waitUntil(fn (): bool => $this->descriptionOf($other) !== null, 20, 'the other project is described');
            $this->assertNotNull($this->pullRow($pulled)['pull_attempt_id'], 'premise: the pull still held its lease');
            $this->assertNull($this->descriptionOf($pulled), 'the project under the pull lease is not described');

            $this->drainPulls(30);
            $deadline = microtime(true) + 30;
            while ($this->descriptionOf($pulled) === null) {
                $this->assertLessThan($deadline, microtime(true), 'the pulled project is described within 30 s of the pull');
                if ($this->laneRow()['run_ended_at'] !== null && DB::table('jobs')->count() === 0) {
                    self::sweep();
                }
                usleep(300_000);
            }
            $this->stopWorkers($work, $pids);
            $pids = [];
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        $fetch = $this->fetchIntervals($dir)[0];
        $work_ = $this->requestedProjects($standIn);
        $this->assertSame([$other, $pulled], $work_, 'the other project first, the pulled one after');
        $requests = $standIn->requests();
        usort($requests, static fn (array $a, array $b): int => $a['started_at'] <=> $b['started_at']);
        $this->assertLessThan($fetch[1], (float) $requests[0]['started_at'], 'premise: the other project was described during the pull');
        $this->assertGreaterThanOrEqual($fetch[1], (float) $requests[1]['started_at'], 'the pulled project\'s material is read only after the pull');
        $this->assertSame('pulled', $this->pullRow($pulled)['pull_result']);
        $this->assertSame($new, $this->repos()->head($dir));
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    #[Test]
    public function a_pull_claim_committed_between_the_candidate_read_and_the_mark_is_refused_1020_retried_and_another_project_taken(): void
    {
        $this->assertReady();
        $this->assertSnapshotIsolation();
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('The other one.'));
        $dirs = [];
        $ids = [];
        [$dirs[0], $ids[0]] = $this->markedProject('one', $owner);
        [$dirs[1], $ids[1]] = $this->markedProject('two', $owner);
        $this->repos()->slowFetch($dirs[0], 8);
        $this->repos()->slowFetch($dirs[1], 8);

        $work = $this->tempDir('pull-at-the-mark');
        $pids = [];
        try {
            $this->assertSame('queued', self::sweep(), 'premise: the describe run starts');
            $pids = $this->forkPullWorkers($work, 1, 90, 60, 'describer', $this->holdAtTheMark($work, $ids, $ids, once: true));
            $this->waitUntil(static fn (): bool => is_file("{$work}/at-mark"), 20, 'the run is at its mark of a project');
            // The run's first candidate is whichever comes first in its order.
            $first = trim((string) file_get_contents("{$work}/at-mark"));
            $this->assertContains($first, $ids, 'premise: the run is at the mark of one of the two');
            $second = $first === $ids[0] ? $ids[1] : $ids[0];

            $this->assertSame(202, $this->pullNow($first, $owner), 'premise: Pull now is accepted');
            $pids += $this->forkPullWorkers($work, 1, 90, 60, 'puller');
            $this->waitUntil(fn (): bool => $this->pullRow($first)['pull_attempt_id'] !== null, 20, 'the pull claim is committed');
            $this->releaseTheMark($work, $first);

            $this->waitUntil(fn (): bool => $this->descriptionOf($second) !== null, 30, 'the other project is described');
            $this->assertNotNull($this->pullRow($first)['pull_attempt_id'], 'premise: the pull lease was live throughout');
            $this->assertNull($this->descriptionOf($first), 'the project under the pull lease is not described');
            $this->assertNull($this->pullRow($first)['describe_attempt_id'], 'the leased row carries no attempt');
            $this->drainPulls(30);
            $this->stopWorkers($work, $pids);
            $pids = [];
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        $marks = self::marks($work);
        $this->assertSame(['before '.$first, 'before '.$second, 'executed '.$second], array_slice($marks, 0, 3), 'the mark of the leased project was refused, then the run marked the other: '.implode(' | ', $marks));
        $this->assertSame([$second], $this->requestedProjects($standIn));
        $this->assertSame('up_to_date', $this->pullRow($first)['pull_result'], 'premise: the pull went on');
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    #[Test]
    public function when_every_candidate_is_taken_at_the_mark_the_run_ends_nothing_within_the_bound_and_the_next_run_starts_normally(): void
    {
        $this->assertReady();
        $this->assertSnapshotIsolation();
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described after.'));
        $ids = [];
        foreach (['one', 'two', 'three', 'four'] as $name) {
            [$dir, $id] = $this->markedProject('every-'.$name, $owner);
            $this->repos()->slowFetch($dir, 10);
            $ids[] = $id;
        }

        $work = $this->tempDir('pull-every-mark');
        $pids = [];
        $leased = [];
        try {
            $this->assertSame('queued', self::sweep(), 'premise: the describe run starts');
            $pids = $this->forkPullWorkers($work, 1, 90, 60, 'describer', $this->holdAtTheMark($work, $ids, $ids));
            $pids += $this->forkPullWorkers($work, 4, 90, 60, 'puller');

            // At each mark, a pull of that project claims it first.
            $deadline = microtime(true) + 40;
            while ($this->laneRow()['run_ended_at'] === null && self::modelAttemptFailure($work) === null) {
                $this->assertLessThan($deadline, microtime(true), 'the run ends within 40 s');
                if (is_file("{$work}/at-mark")) {
                    $project = trim((string) file_get_contents("{$work}/at-mark"));
                    $this->assertSame(202, $this->pullNow($project, $owner), 'premise: Pull now is accepted');
                    $this->waitUntil(fn (): bool => $this->pullRow($project)['pull_attempt_id'] !== null, 20, 'the pull claim is committed');
                    $leased[] = $project;
                    $this->releaseTheMark($work, $project);
                }
                usleep(50_000);
            }
            $this->assertNotSame([], $leased, 'premise: the run lost at least one mark to a pull');
            $marks = self::marks($work);
            $this->assertNull(
                self::modelAttemptFailure($work),
                'no model work attempt failed (marks: '.implode(', ', array_map(static fn (string $m): string => substr($m, 0, 16), $marks))
                    .'; lane: '.json_encode(array_intersect_key($this->laneRow(), array_flip(['run_ended_at', 'run_end_reason', 'queued_token', 'attempt_id']))).')'
            );
            $this->assertLessThanOrEqual(9, count($marks), 'at most 3 x 3 tries');
            $this->assertSame('nothing', $this->laneRow()['run_end_reason'], 'the run ends with nothing');
            $this->assertSame([], $standIn->requests(), 'no request was sent');

            // After the pulls, the next run starts normally.
            $this->drainPulls(60);
            $this->assertSame('queued', self::sweep(), 'the next run starts normally');
            $this->waitUntil(fn (): bool => $this->laneRow()['run_ended_at'] !== null && DB::table('jobs')->count() === 0, 40, 'the next run has ended');
            $this->stopWorkers($work, $pids);
            $pids = [];
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        foreach ($ids as $id) {
            $this->assertSame('Described after.', $this->descriptionOf($id), 'described by the next run');
        }
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    #[Test]
    public function a_location_row_changed_in_an_open_transaction_while_the_mark_waits_is_retried_and_described_at_once(): void
    {
        $this->assertReady();
        $this->assertSnapshotIsolation();
        $owner = $this->makeRealUser();
        $standIn = $this->chosenStandIn($owner, ModelStandIn::ok('Described at once.'));
        [, $id] = $this->markedProject('held-row', $owner);

        $work = $this->tempDir('pull-held-row');
        $pids = [];
        try {
            $this->assertSame('queued', self::sweep(), 'premise: the describe run starts');
            $pids = $this->forkPullWorkers($work, 1, 90, 60, 'describer', $this->holdAtTheMark($work, [$id], [$id]));
            $this->waitUntil(static fn (): bool => is_file("{$work}/at-mark"), 20, 'the run is at its mark');

            DB::beginTransaction();
            try {
                DB::table('project_portfolio_locations')
                    ->where('node_id', self::NODE_A)
                    ->where('project_id', $id)
                    ->update(['next_check_at' => DB::raw('next_check_at + INTERVAL 1 SECOND')]);
                $this->releaseTheMark($work, $id);
                usleep(3_000_000); // the forked mark waits for this row meanwhile
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            $committed = microtime(true);

            $this->waitUntil(fn (): bool => $this->descriptionOf($id) !== null, 20, 'the project is described');
            $described = microtime(true);
            $this->waitUntil(fn (): bool => $this->laneRow()['run_ended_at'] !== null && DB::table('jobs')->count() === 0, 30, 'the run has ended');
            $this->stopWorkers($work, $pids);
            $pids = [];
        } finally {
            if ($pids !== []) {
                $this->stopWorkers($work, $pids);
            }
        }

        $this->assertLessThan(15, $described - $committed, 'described at once after the commit (no stall)');
        $this->assertSame('Described at once.', $this->descriptionOf($id));
        $this->assertSame(['before '.$id, 'before '.$id, 'executed '.$id], array_slice(self::marks($work), 0, 3), 'the waiting mark was refused once, then made again');
        $this->assertSame([$id], $this->requestedProjects($standIn));
        $this->assertSame('nothing', $this->laneRow()['run_end_reason'], 'the run ends normally');
        $this->assertNothingWentWrong($work);
        $this->removeDir($work);
    }

    // ------------------------------------------------------------------

    /** MariaDB refuses an UPDATE of a row changed since the transaction's snapshot (1020). */
    private function assertSnapshotIsolation(): void
    {
        $this->assertSame(1, (int) DB::selectOne('SELECT @@GLOBAL.innodb_snapshot_isolation AS v')->v, 'premise: innodb_snapshot_isolation is on');
    }

    /**
     * A git project whose README carries a unique marker (so each model
     * request names its project), added and checked. Returns [dir, id, pusher].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function markedProject(string $name, User $owner): array
    {
        $marker = 'Marker '.Str::random(12).'.';
        $project = $this->pullableProject($name, $owner, $marker."\n");
        $this->describeMarkers[$marker] = $project[1];

        return $project;
    }

    /** A marked git project, described by a describe sweep a minute later (this process's queue). */
    private function describedProject(string $name, User $owner): array
    {
        $project = $this->markedProject($name, $owner);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', self::sweep(), 'premise: a describe run starts');
        for ($jobs = 0; DB::table('jobs')->count() > 0; $jobs++) {
            $this->assertLessThan(10, $jobs, 'premise: the queue drains');
            $this->workTheQueueOnce();
        }
        $this->assertNotNull($this->descriptionOf($project[1]), 'premise: described');

        return $project;
    }

    private function descriptionOf(string $id): ?string
    {
        return DB::table('project_portfolio_projects')->where('id', $id)->value('description');
    }

    /** The pull job runs of $project the workers logged as ended. */
    private function endedPullRuns(string $work, string $project): int
    {
        return count(array_filter(
            self::pullJobRuns($work),
            static fn (array $run): bool => $run['project'] === $project && $run['end'] !== null,
        ));
    }

    /**
     * For the describe worker: before the run's attempt UPDATE of the
     * location row of a project in $projects (the first time for each;
     * with $once, only the first such UPDATE of any of them),
     * write the project to "{$work}/at-mark" and wait (bounded) for
     * "{$work}/mark-go-<project>". Every such UPDATE is logged to
     * "{$work}/marks", for every project in $logged, before it runs ("before <project>") and when it has
     * run ("executed <project>"); one that the engine refused has no
     * "executed" line.
     *
     * @param list<string> $projects
     * @param list<string> $logged
     */
    private function holdAtTheMark(string $work, array $projects, array $logged, bool $once = false): callable
    {
        return static function () use ($work, $projects, $logged, $once): void {
            $state = new \stdClass();
            $state->held = [];
            $projectOf = static function (string $query, array $bindings) use ($logged): ?string {
                if (preg_match('/^update [`"]?project_portfolio_locations[`"]? set [`"]?(describe|note)_attempt_id[`"]?/i', $query) !== 1) {
                    return null;
                }
                foreach ($bindings as $binding) {
                    if (is_string($binding) && in_array($binding, $logged, true)) {
                        return $binding;
                    }
                }

                return null;
            };
            DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($work, $state, $projectOf, $projects, $once): void {
                $project = $projectOf($query, $bindings);
                if ($project === null) {
                    return;
                }
                self::logLine("{$work}/marks", 'before '.$project);
                if (!in_array($project, $projects, true) || in_array($project, $state->held, true) || ($once && $state->held !== [])) {
                    return;
                }
                $state->held[] = $project;
                file_put_contents("{$work}/at-mark", $project);
                $deadline = microtime(true) + 30;
                while (!is_file("{$work}/mark-go-{$project}") && microtime(true) < $deadline) {
                    usleep(10_000);
                }
            });
            DB::listen(static function (QueryExecuted $event) use ($work, $projectOf): void {
                $project = $projectOf($event->sql, $event->bindings);
                if ($project !== null) {
                    self::logLine("{$work}/marks", 'executed '.$project);
                }
            });
        };
    }

    /** Let the held mark of $project go on. */
    private function releaseTheMark(string $work, string $project): void
    {
        @unlink("{$work}/at-mark");
        touch("{$work}/mark-go-{$project}");
    }

    /** @return list<string> the mark lines the describe worker logged */
    private static function marks(string $work): array
    {
        return self::readLines("{$work}/marks");
    }

    /** What a worker logged with "a model work attempt failed", or null when none was logged. */
    private static function modelAttemptFailure(string $work): ?string
    {
        foreach (self::workerEvents($work) as $event) {
            if (($event['event'] ?? '') === 'log' && str_contains((string) $event['message'], 'a model work attempt failed')) {
                return (string) $event['message'].' '.json_encode($event['context'] ?? []);
            }
        }

        return null;
    }
}
