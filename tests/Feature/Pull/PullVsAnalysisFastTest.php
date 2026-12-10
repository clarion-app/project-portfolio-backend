<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A pull and a description or change-note request never work on the same
 * project at once (the fast half; the real-engine half forks workers).
 *
 * - A live note or description attempt on the project: the pull job's
 *   claim loses, its token is cleared and the Pull now request kept; the
 *   next sweep after the attempt queues and pulls it. An attempt id with
 *   no attempt time is not live and blocks nothing.
 * - A live pull lease: the describe run takes another project or ends
 *   with nothing, reads nothing in the pulled directory, and describes or
 *   notes the project after the pull.
 * - A pull lease taken between the run's candidate read and its mark of
 *   the project: the run tries again with fresh candidates and takes
 *   another; when that keeps happening, it ends with nothing after three
 *   rounds, and the next run starts normally.
 *
 * "While the other holds the project" happens inside the running job:
 * the test's queue worker takes the other job from inside the first one
 * (one job at a time, through the real queue), or, for the race, a
 * listener the test registers writes the lease a pull claim leaves.
 */
class PullVsAnalysisFastTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;

    private PullRepoBuilder $repos;

    private User $owner;

    /** The listener state of the race tests (beforeExecuting listeners cannot be removed). */
    private ?\stdClass $race = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        $this->owner = $this->makeUser();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        try {
            if ($this->race !== null) {
                $this->race->armed = false;
            }
            Carbon::setTestNow();
            $this->stopStandIns();
            $this->repos->cleanup();
            $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        } finally {
            parent::tearDown();
        }
    }

    // ---- a live attempt blocks the pull claim -------------------------

    #[Test]
    public function a_live_note_attempt_makes_the_pull_claim_lose_and_the_project_is_pulled_after_it(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('A note.')]);
        [$dir, $id, $pusher] = $this->pullable('noted');
        $this->describedFirst($id, $s);
        file_put_contents($dir.'/notes.txt', "uncommitted\n");
        $this->scanAt(null, $id);
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed');

        $this->pullNowDuringTheRequest($id, $dir, $pusher, 'note_attempt_id');
        $this->assertCount(1, self::noteRequests($s), 'premise: the note was asked for');
        $this->assertCount(1, $this->notesOf($id), 'the note is written');
    }

    #[Test]
    public function a_live_description_attempt_makes_the_pull_claim_lose_and_the_project_is_pulled_after_it(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.')]);
        [$dir, $id, $pusher] = $this->pullable('described');

        $this->pullNowDuringTheRequest($id, $dir, $pusher, 'describe_attempt_id');
        $this->assertSame('Described.', $this->projectRow($id)['description'], 'the description is written');
        $this->assertCount(1, $s->requests());
    }

    #[Test]
    public function a_note_attempt_id_without_an_attempt_time_does_not_block_the_pull_claim(): void
    {
        [$dir, $id, $pusher] = $this->pullable('stale-id');
        $this->repos->pushCommits($pusher, 1);
        // The state an attempt id with no time leaves (not live, as the analysis readers treat it).
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['note_attempt_id' => 'b1b1b1b1-0000-4000-8000-000000000001', 'note_attempted_at' => null]);

        $this->postPullNow($id)->assertStatus(202);
        $this->workUntilEmpty();

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($this->repos->head($pusher), $this->repos->head($dir));
        $this->assertNoFailedJobs();
    }

    // ---- a live pull lease keeps the analysis off the row -------------

    #[Test]
    public function a_live_pull_lease_makes_the_describe_run_take_another_project_and_the_pulled_one_is_described_after(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Second described.'), ModelStandIn::ok('First described.')]);
        [$dir, $id, $pusher] = $this->pullable('pulled-first');
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        [, $other] = $this->pullable('other');
        $this->repos->gitLogging($dir);
        $this->repos->pushCommits($pusher, 1);

        $during = $this->analysisDuringThePull($id, $dir, $s, $other);
        $this->pullNowAndWork($id);

        $this->assertRanDuringThePull($during->state);
        $this->assertSame(0, $during->gitInDir, 'no git process ran in the pulled directory during the run');
        $this->assertSame(['Second described.', null], $during->descriptions, 'during the pull the run took the other project only');
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);

        // After the pull the run goes on (its next job, worked with the
        // queue above, or the next sweep) and describes the pulled project.
        if ($this->projectRow($id)['description'] === null) {
            Carbon::setTestNow(Carbon::now('UTC')->addMinute());
            $this->assertSame('queued', $this->describeAndWork());
        }
        $this->assertSame('First described.', $this->projectRow($id)['description'], 'described after the pull');
        $this->assertCount(2, $s->requests());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_live_pull_lease_on_the_only_candidate_ends_the_run_with_nothing_and_it_is_described_after(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described after.')]);
        [$dir, $id, $pusher] = $this->pullable('only');
        $this->repos->gitLogging($dir);
        $this->repos->pushCommits($pusher, 1);

        $during = $this->analysisDuringThePull($id, $dir, $s);
        $this->pullNowAndWork($id);

        $this->assertRanDuringThePull($during->state);
        $this->assertSame(0, $during->gitInDir, 'no git process ran in the pulled directory during the run');
        $this->assertSame([], $during->requests, 'no model request during the pull');
        $this->assertNull($this->projectRow($id)['description']);
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);

        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame('Described after.', $this->projectRow($id)['description'], 'described after the pull');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_live_pull_lease_keeps_an_owed_note_waiting_until_after_the_pull(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('Noted after.')]);
        [$dir, $id, $pusher] = $this->pullable('note-waits');
        $this->describedFirst($id, $s);
        file_put_contents($dir.'/notes.txt', "uncommitted\n");
        $this->scanAt(null, $id);
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed');
        $this->repos->gitLogging($dir);
        $this->repos->pushCommits($pusher, 1);

        $during = $this->analysisDuringThePull($id, $dir, $s);
        $this->pullNowAndWork($id);

        $this->assertRanDuringThePull($during->state);
        $this->assertSame(0, $during->gitInDir, 'no material read of the pulled directory during the pull');
        $this->assertSame([], $during->requests, 'no note request during the pull');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true));
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);

        $this->assertSame('queued', $this->scanAndNote($id));
        $this->assertCount(1, self::noteRequests($s), 'noted after the pull');
        $this->assertSame('Noted after.', $this->notesOf($id)[0]['text']);
    }

    // ---- the race between the candidate read and the mark --------------

    #[Test]
    public function a_pull_lease_taken_between_the_candidate_read_and_the_mark_makes_the_run_take_another_project(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('The other one.')]);
        [, $first] = $this->pullable('first');
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        [, $second] = $this->pullable('second');

        $this->race = $this->leaseAtTheMark([$first, $second], everyMark: false);
        $this->assertSame('queued', $this->describe());
        $this->workUntilEmpty();
        $this->race->armed = false;

        $this->assertSame([$first], $this->race->leased, 'premise: the lease was taken at the mark of the first candidate');
        $this->assertNull($this->projectRow($first)['description'], 'the project under the pull lease is not described');
        $this->assertSame('The other one.', $this->projectRow($second)['description'], 'the run took another candidate');
        $this->assertNull($this->locationRow($first)['describe_attempt_id'], 'the leased row carries no attempt');
        $this->assertNotNull($this->locationRow($first)['pull_until'], 'the pull lease stays');
        $this->assertCount(1, $s->requests());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function when_every_mark_loses_to_a_pull_lease_the_run_ends_with_nothing_after_three_rounds_and_the_next_run_starts_normally(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('The fourth.')]);
        $ids = [];
        foreach (['one', 'two', 'three', 'four'] as $name) {
            [, $ids[]] = $this->pullable($name);
            Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        }

        $this->race = $this->leaseAtTheMark($ids, everyMark: true);
        $this->assertSame('queued', $this->describe());
        $this->workUntilEmpty();
        $this->race->armed = false;

        $this->assertSame(array_slice($ids, 0, 3), $this->race->leased, 'three rounds, each losing its mark to a pull lease');
        $this->assertSame('nothing', $this->lane()['run_end_reason'], 'the run ends with nothing');
        $this->assertSame([], $s->requests(), 'no request was sent');
        foreach ($ids as $id) {
            $this->assertNull($this->projectRow($id)['description']);
        }
        $this->assertNoFailedJobs();

        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describeAndWork(), 'the next run starts normally');
        $this->assertSame('The fourth.', $this->projectRow($ids[3])['description'], 'it takes the project with no pull lease');
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /**
     * A clone of a fresh remote, added by the owner and checked. Returns
     * the directory, the project id and a pusher.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function pullable(string $name): array
    {
        $bare = $this->repos->bareRemote($name.'-remote');
        $dir = $this->repos->clone($bare, $name);
        $pusher = $this->repos->pusher($bare, $name.'-pusher');
        $id = $this->addPullRepo($this->repos, $dir, $this->owner);

        return [$dir, $id, $pusher];
    }

    /**
     * One worker run of the next job on the database queue, from inside a
     * job that is running: the real worker, without forgetting the running
     * job's scoped instances.
     */
    private function workTheNextJobFromInside(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) config('project-portfolio.queue', 'default'),
        ]);
    }

    /**
     * A commit is pushed; the describe sweep queues the run; inside its
     * job, once the model has answered (the attempt on the row named by
     * $attemptColumn is live), Pull now is asked over HTTP and its job is
     * worked. The pull's claim must lose: no fetch, token cleared, request
     * kept. After the run, the next sweep queues the pull and it pulls.
     */
    private function pullNowDuringTheRequest(string $id, string $dir, string $pusher, string $attemptColumn): void
    {
        $new = $this->repos->pushCommits($pusher, 1);
        $from = $this->repos->head($dir);
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        $seen = new \stdClass();
        $during = $this->duringTheRequest(function () use ($id, $dir, $attemptColumn, $seen): void {
            $seen->attempt = $this->locationRow($id)[$attemptColumn];
            $seen->status = $this->postPullNow($id)->status();
            $seen->queued = $this->queuedPullJobs();
            $this->workTheNextJobFromInside();
            $seen->pull = $this->pullColumns($id);
            $seen->git = $this->gitSubcommands($dir, allowEmpty: true);
        });
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describe(), 'premise: the run starts');
        $this->workQueueOnce();

        $this->assertRanDuringTheRequest($during);
        $this->assertNotNull($seen->attempt, 'premise: the attempt was live on the row');
        $this->assertSame(202, $seen->status, 'premise: Pull now was accepted');
        $this->assertSame(1, $seen->queued, 'premise: its job was queued');
        $this->assertNotContains('fetch', $seen->git, 'no fetch while the attempt was live');
        $this->assertNull($seen->pull['pull_result'], 'no result');
        $this->assertNull($seen->pull['pull_attempt_id'], 'the claim lost');
        $this->assertNull($seen->pull['pull_queued_token'], 'the token is cleared');
        $this->assertNotNull($seen->pull['pull_requested_at'], 'the Pull now request is kept');
        $this->assertSame($from, $this->repos->head($dir));
        $this->assertSame(0, $this->queuedPullJobs(), 'no pull job is left on the queue');
        $this->workUntilEmpty(); // the rest of the run
        $this->assertSame(0, $this->queuedPullJobs(), 'the run queued no pull');
        $this->assertNull($this->locationRow($id)[$attemptColumn], 'premise: the attempt is over');
        $this->assertNull($this->pullColumns($id)['pull_result'], 'premise: still not pulled');

        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'the next sweep after the attempt queues it');
        $this->workUntilEmpty();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($new, $this->repos->head($dir));
        $this->assertNoFailedJobs();
    }

    /**
     * Inside the next pull of $id, while its lease is live: the describe
     * sweep, and the run's job worked when one was queued. Records whether
     * any git process started in $dir, which model requests were made
     * meanwhile, and (with $other) the descriptions of $other and $id
     * right after the run's job.
     */
    private function analysisDuringThePull(string $id, string $dir, ModelStandIn $s, ?string $other = null): \stdClass
    {
        $during = new \stdClass();
        $during->gitInDir = null;
        $during->requests = null;
        $during->state = $this->duringThePull($id, function () use ($id, $dir, $s, $other, $during): void {
            $git = count($this->gitLog($dir, allowEmpty: true));
            $requests = count($s->requests());
            if ($this->describe() === 'queued') {
                $this->workTheNextJobFromInside();
            }
            $during->gitInDir = count($this->gitLog($dir, allowEmpty: true)) - $git;
            $during->requests = array_slice($s->requests(), $requests);
            $during->descriptions = $other === null ? null : [$this->projectRow($other)['description'], $this->projectRow($id)['description']];
        });

        return $during;
    }

    /** Pull now over HTTP, then the queue worked until empty. */
    private function pullNowAndWork(string $id): void
    {
        $this->postPullNow($id)->assertStatus(202);
        $this->workUntilEmpty();
    }

    /**
     * A listener that, when the describe run's mark of a project's
     * location row (its attempt UPDATE) is about to run, first gives that
     * row a live pull lease with a plain UPDATE: the state a pull claim
     * committed just then leaves. Only rows of $ids are leased; with
     * $everyMark false, only at the first mark. The fast suite has one
     * connection, so the lease is written inside the run's transaction;
     * it is written again after a rollback, as a lease committed by
     * another worker would still be there.
     */
    private function leaseAtTheMark(array $ids, bool $everyMark): \stdClass
    {
        $race = new \stdClass();
        $race->armed = true;
        $race->busy = false;
        $race->leased = [];
        $until = Carbon::now('UTC')->addMinutes(10);
        $lease = static function (string $projectId) use ($until): void {
            DB::table('project_portfolio_locations')
                ->where('node_id', self::NODE_A)
                ->where('project_id', $projectId)
                ->update(['pull_until' => $until, 'pull_attempt_id' => 'c2c2c2c2-0000-4000-8000-'.substr(hash('sha256', $projectId), 0, 12)]);
        };

        DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($race, $ids, $everyMark, $lease): void {
            if (! $race->armed || $race->busy) {
                return;
            }
            if (preg_match('/^update [`"]?project_portfolio_locations[`"]? set [`"]?(describe|note)_attempt_id[`"]?/i', $query) !== 1) {
                return;
            }
            $projectId = null;
            foreach ($bindings as $binding) {
                if (is_string($binding) && in_array($binding, $ids, true)) {
                    $projectId = $binding;
                }
            }
            if ($projectId === null || in_array($projectId, $race->leased, true)) {
                return;
            }
            $race->busy = true;
            try {
                $lease($projectId);
                $race->leased[] = $projectId;
                if (! $everyMark) {
                    $race->armed = false;
                }
            } finally {
                $race->busy = false;
            }
        });

        Event::listen(TransactionRolledBack::class, static function () use ($race, $lease): void {
            if ($race->busy) {
                return;
            }
            $race->busy = true;
            try {
                foreach ($race->leased as $projectId) {
                    $lease($projectId);
                }
            } finally {
                $race->busy = false;
            }
        });

        return $race;
    }
}
