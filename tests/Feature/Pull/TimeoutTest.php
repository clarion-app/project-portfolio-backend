<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\HttpStandIn;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\SilentListener;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A remote that never answers, pulled through the sweep and the queue:
 * the fetch ends at its own limit (`timeout` stops git and its children,
 * `git-remote-http` included), the result is `remote_timeout` with a
 * back-off of one interval, and the directory is unchanged. The pull's
 * overall deadline also bounds a fetch whose own limit would outlast it.
 */
class TimeoutTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    /** @var list<HttpStandIn|SilentListener> */
    private array $standIns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function silentRemotes(): array
    {
        return [
            'git:// listener that never answers' => ['git'],
            'http server that sleeps'            => ['http'],
        ];
    }

    #[Test]
    #[DataProvider('silentRemotes')]
    public function a_remote_that_never_answers_ends_at_the_fetch_limit(string $kind): void
    {
        $this->limits(fetch: 3, update: 3, pull: 10);
        [$address, $port] = $this->silentRemote($kind);
        [$dir, $id] = $this->cloneAt($address);
        $before = PullSnapshot::take($dir);

        $start = microtime(true);
        $at = $this->firstPull();
        $elapsed = microtime(true) - $start;

        $pull = $this->pullColumns($id);
        $this->assertSame('remote_timeout', $pull['pull_result']);
        $this->assertSame(self::pullSentence('remote_timeout'), $pull['pull_message']);
        $this->assertGreaterThanOrEqual(3.0, $elapsed, 'premise: the fetch ran until its limit');
        $this->assertLessThan(3 + 5 + 2, $elapsed, 'ended within the fetch limit, the kill-after and a margin');
        $this->assertSame([], self::leftNaming($port), 'no git, git-remote-* or ssh process naming the port is left');
        $this->assertSame([], StandInProcess::leftOver($dir), 'no process naming the directory is left');
        PullSnapshot::assertUnchanged($before);
        $this->assertSame(1, (int) $pull['pull_failures'], 'a failure that backs off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'tried again one interval later');
    }

    #[Test]
    public function the_overall_deadline_bounds_a_fetch_whose_own_limit_would_outlast_it(): void
    {
        // The fetch's own limit (8 s) is longer than what is left of the
        // pull's 10 s once the address read has taken 5 s of it.
        $this->limits(fetch: 8, update: 2, pull: 10);
        [$address, $port] = $this->silentRemote('http');
        [$dir, $id] = $this->cloneAt($address);
        $this->repos->builder()->sleepFor($dir, 5, ['ls-remote']);
        $this->repos->timeoutLogging($dir);

        $start = microtime(true);
        $this->firstPull();
        $elapsed = microtime(true) - $start;

        $pull = $this->pullColumns($id);
        $this->assertSame('remote_timeout', $pull['pull_result']);
        $fetch = array_values(array_filter(
            $this->repos->timeoutLog($dir),
            static fn (string $line): bool => in_array('fetch', explode(' ', $line), true),
        ));
        $this->assertCount(1, $fetch, 'one fetch');
        $this->assertSame(1, preg_match('/args: --kill-after=5 (\S+) /', $fetch[0], $m), $fetch[0]);
        $this->assertLessThan(8.0, (float) $m[1], 'the fetch got only what was left of the deadline');
        $this->assertLessThanOrEqual(10 - 5 + 0.5, (float) $m[1]);
        $this->assertLessThan(10 + 5 + 2, $elapsed, 'the whole pull ended within its deadline, the kill-after and a margin');
        $this->assertSame([], self::leftNaming($port));
    }

    // ------------------------------------------------------------------

    /** Set the pull's limits (the boot guard's inequalities still hold). */
    private function limits(int $fetch, int $update, int $pull): void
    {
        config([
            'project-portfolio.pull_fetch_seconds'  => $fetch,
            'project-portfolio.pull_update_seconds' => $update,
            'project-portfolio.pull_seconds'        => $pull,
            'project-portfolio.pull_claim_seconds'  => $pull + 40,
        ]);
    }

    /** @return array{0: string, 1: int} the address and the port */
    private function silentRemote(string $kind): array
    {
        if ($kind === 'git') {
            $listener = SilentListener::start();
            $this->standIns[] = $listener;

            return [$listener->gitUrl('/repo.git'), $listener->port()];
        }
        $slow = HttpStandIn::slow(60);
        $this->standIns[] = $slow;

        return [$slow->url(), $slow->port()];
    }

    /** @return array{0: string, 1: string} */
    private function cloneAt(string $address): array
    {
        $bare = $this->repos->bareRemote('silent-remote');
        $dir = $this->repos->clone($bare, 'silent-clone');
        $this->repos->remoteAddress($dir, $address);

        return [$dir, $this->addPullRepo($this->repos, $dir)];
    }

    /** The git, git-remote-* and ssh processes whose command line names 127.0.0.1:$port. */
    private static function leftNaming(int $port): array
    {
        return array_values(array_filter(
            StandInProcess::naming('127.0.0.1:'.$port),
            static fn (string $line): bool => preg_match('~^\d+: (\S*/)?(git|git-remote-\S+|ssh|timeout|setsid)\b~', $line) === 1,
        ));
    }
}
