<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A remote that cannot be reached backs off: consecutive failures wait 1,
 * 2, 4, 8, 16, then 24 hours, each measured from the start of the attempt
 * that failed, and the sweep (run every simulated minute) queues nothing
 * before the wait is over. One successful pull returns to the interval
 * and clears the sentence. A changed remote address waits for the time
 * already scheduled, then counts from one again; Pull now tries at once,
 * and its own failure counts. A clock moved backwards queues nothing
 * early. Nothing on disk changes while the remote is unreachable, and the
 * password in the address is never stored, shown, logged or queued.
 *
 * The remotes are a closed port on 127.0.0.1 and a host under the
 * `invalid.` top-level domain, which no resolver answers.
 */
class UnreachableTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const SECRET = 's3cr3tpw';

    private PullRepoBuilder $repos;

    /** @var list<string> every message logged, with its context, as text */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function consecutive_failures_wait_1_2_4_8_16_24_and_24_hours_from_each_start(): void
    {
        [$dir, $id] = $this->unreachableClone($this->closedPortAddress());
        $before = PullSnapshot::take($dir);

        $start = $this->firstPull();
        $this->assertFailure($id, 'unreachable', 1, $start->copy()->addHours(1));

        $failures = 1;
        foreach ([2, 4, 8, 16, 24, 24] as $hours) {
            $failures++;
            $due = Carbon::parse($this->pullColumns($id)['pull_next_at'], 'UTC');
            // The result is written 30 s after the attempt started: the
            // wait is measured from the start, not from the write.
            $started = $this->attemptAt($due, $id, advanceDuringThePull: 30);
            $this->assertSame($due->toDateTimeString(), $started->toDateTimeString(), 'tried exactly when the wait was over');
            $this->assertFailure($id, 'unreachable', $failures, $started->copy()->addHours($hours));
        }

        PullSnapshot::assertUnchanged($before, 'nothing on disk changes while the remote cannot be reached');
        $this->assertNoSecretAnywhere($id);
    }

    #[Test]
    public function an_unresolvable_host_is_unreachable_and_backs_off(): void
    {
        [$dir, $id] = $this->unreachableClone('https://user:'.self::SECRET.'@clarion-pull-test.invalid/repo.git');
        $before = PullSnapshot::take($dir);

        $start = $this->firstPull();
        $this->assertFailure($id, 'unreachable', 1, $start->copy()->addHours(1));

        $started = $this->attemptAt($start->copy()->addHours(1), $id);
        $this->assertFailure($id, 'unreachable', 2, $started->copy()->addHours(2));

        PullSnapshot::assertUnchanged($before);
        $this->assertNoSecretAnywhere($id);
    }

    #[Test]
    public function one_success_returns_to_the_interval_and_clears_the_sentence(): void
    {
        $bare = $this->repos->bareRemote();
        [$dir, $id] = $this->unreachableClone($this->closedPortAddress(), $bare);
        $new = $this->repos->pushCommits($this->repos->pusher($bare), 2);

        $start = $this->firstPull();
        $started = $this->attemptAt($start->copy()->addHours(1), $id);
        $started = $this->attemptAt($started->copy()->addHours(2), $id);
        $this->assertFailure($id, 'unreachable', 3, $started->copy()->addHours(4));

        // The remote of the same name now points at a working remote.
        $this->repos->remoteAddress($dir, $bare);
        $started = $this->attemptAt($started->copy()->addHours(4), $id);

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame(self::pullSentence('pulled', ['n' => 2]), $pull['pull_message'], 'the failure sentence is gone');
        $this->assertSame(0, (int) $pull['pull_failures'], 'one success resets the count');
        $this->assertSame($started->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'back to the interval');
        $this->assertSame($new, $this->repos->head($dir));
    }

    #[Test]
    public function a_changed_remote_address_waits_for_the_scheduled_time_then_counts_from_one(): void
    {
        [$dir, $id] = $this->unreachableClone($this->closedPortAddress());

        $start = $this->firstPull();
        $started = $this->attemptAt($start->copy()->addHours(1), $id);
        $started = $this->attemptAt($started->copy()->addHours(2), $id);
        $this->assertFailure($id, 'unreachable', 3, $started->copy()->addHours(4));
        $keyBefore = $this->pullColumns($id)['pull_remote_key'];
        $this->assertNotNull($keyBefore, 'premise: the failed attempts recorded the remote key');

        // Another address (another port: a different redacted address).
        $this->repos->remoteAddress($dir, $this->closedPortAddress());
        $started = $this->attemptAt($started->copy()->addHours(4), $id);

        $this->assertFailure($id, 'unreachable', 1, $started->copy()->addHours(1));
        $this->assertNotSame($keyBefore, $this->pullColumns($id)['pull_remote_key'], 'the new address has its own key');

        // From there it counts on.
        $started = $this->attemptAt($started->copy()->addHours(1), $id);
        $this->assertFailure($id, 'unreachable', 2, $started->copy()->addHours(2));
    }

    #[Test]
    public function pull_now_with_a_changed_address_tries_at_once_and_counts_from_one(): void
    {
        [$dir, $id] = $this->unreachableClone($this->closedPortAddress());

        $start = $this->firstPull();
        $started = $this->attemptAt($start->copy()->addHours(1), $id);
        $started = $this->attemptAt($started->copy()->addHours(2), $id);
        $this->assertFailure($id, 'unreachable', 3, $started->copy()->addHours(4));

        $this->repos->remoteAddress($dir, $this->closedPortAddress());
        $asked = $this->pullNowAt($started->copy()->addMinutes(10), $id);

        $this->assertFailure($id, 'unreachable', 1, $asked->copy()->addHours(1));
    }

    #[Test]
    public function pull_now_during_back_off_pulls_at_once_and_its_failure_counts(): void
    {
        [, $id] = $this->unreachableClone($this->closedPortAddress());

        $start = $this->firstPull();
        $started = $this->attemptAt($start->copy()->addHours(1), $id);
        $started = $this->attemptAt($started->copy()->addHours(2), $id);
        $this->assertFailure($id, 'unreachable', 3, $started->copy()->addHours(4));

        $asked = $this->pullNowAt($started->copy()->addMinutes(10), $id);

        $this->assertFailure($id, 'unreachable', 4, $asked->copy()->addHours(8));
        $this->assertNull($this->pullColumns($id)['pull_requested_at'], 'the request was taken');
    }

    #[Test]
    public function a_clock_moved_back_queues_nothing_early_and_shortens_no_wait(): void
    {
        [, $id] = $this->unreachableClone($this->closedPortAddress());

        $start = $this->firstPull();
        $started = $this->attemptAt($start->copy()->addHours(1), $id);
        $due = $started->copy()->addHours(2);
        $this->assertFailure($id, 'unreachable', 2, $due);

        // The node's clock jumps 2 hours back.
        Carbon::setTestNow($started->copy()->subHours(2));
        $again = $this->attemptAt($due, $id);

        $this->assertSame($due->toDateTimeString(), $again->toDateTimeString(), 'not tried before the wait was over');
        $this->assertFailure($id, 'unreachable', 3, $again->copy()->addHours(4));
    }

    // ------------------------------------------------------------------

    /** An http address on a closed 127.0.0.1 port, with a user and password in it. */
    private function closedPortAddress(): string
    {
        return 'http://user:'.self::SECRET.'@127.0.0.1:'.StandInProcess::freePort().'/repo.git';
    }

    /**
     * A clone of $bare (a fresh bare remote by default) whose `origin`
     * points at $address, added and checked. Returns the directory and the
     * project id.
     *
     * @return array{0: string, 1: string}
     */
    private function unreachableClone(string $address, ?string $bare = null): array
    {
        $bare ??= $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->remoteAddress($dir, $address);

        return [$dir, $this->addPullRepo($this->repos, $dir)];
    }

    /**
     * Run the sweep every simulated minute from the clock up to $due:
     * before $due nothing may be queued; at $due one job is queued (its
     * payload carries no secret) and worked. With $advanceDuringThePull
     * the clock moves that many seconds on while the job holds its lease,
     * so its result is written later than it started. Returns $due.
     */
    private function attemptAt(Carbon $due, string $projectId, int $advanceDuringThePull = 0): Carbon
    {
        $due = $due->copy()->setTimezone('UTC');
        $t = Carbon::now('UTC')->addMinute();
        while ($t->lessThan($due)) {
            Carbon::setTestNow($t);
            $this->pullSweep();
            $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued before the wait is over (at '.$t->toDateTimeString().', due '.$due->toDateTimeString().')');
            $t = $t->copy()->addMinute();
        }

        Carbon::setTestNow($due);
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'the pull is queued when the wait is over ('.$due->toDateTimeString().')');
        $this->assertStringNotContainsString(self::SECRET, json_encode($this->queuedJobPayloads()), 'the queued job carries no secret');

        $state = null;
        if ($advanceDuringThePull > 0) {
            $state = $this->duringThePull($projectId, static function () use ($due, $advanceDuringThePull): void {
                Carbon::setTestNow($due->copy()->addSeconds($advanceDuringThePull));
            });
        }
        $this->workUntilEmpty();
        if ($state !== null) {
            $this->assertRanDuringThePull($state);
        }

        return $due;
    }

    /**
     * Pull now at $at: the request is recorded on the row as the Pull now
     * endpoint records it, and the next sweep (the same minute) queues it
     * whatever the wait; the job is worked. Returns $at.
     */
    private function pullNowAt(Carbon $at, string $projectId): Carbon
    {
        Carbon::setTestNow($at);
        $this->pullSweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: still waiting, nothing due');

        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $projectId)
            ->update(['pull_requested_at' => $at]);
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'Pull now is queued at once, whatever the wait');
        $this->workUntilEmpty();

        return $at;
    }

    private function assertFailure(string $projectId, string $code, int $failures, Carbon $next): void
    {
        $pull = $this->pullColumns($projectId);
        $this->assertSame($code, $pull['pull_result']);
        $this->assertSame(self::pullSentence($code), $pull['pull_message']);
        $this->assertSame($failures, (int) $pull['pull_failures'], 'consecutive failures');
        $this->assertSame($next->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), "after {$failures} failure(s) the next attempt waits until then");
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertNull($pull['pull_fetched_at'], 'nothing was ever fetched');
        $this->assertStringNotContainsString(self::SECRET, (string) $pull['pull_message']);
    }

    private function assertNoSecretAnywhere(string $projectId): void
    {
        $this->assertStringNotContainsString(self::SECRET, json_encode($this->pullColumns($projectId)), 'not stored');
        $this->assertStringNotContainsString(self::SECRET, json_encode($this->shownProject($projectId)), 'not shown');
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString(self::SECRET, $line, 'not logged');
        }
        $this->assertStringNotContainsString(self::SECRET, json_encode(DB::table('failed_jobs')->get()), 'no failed job carries it');
    }
}
