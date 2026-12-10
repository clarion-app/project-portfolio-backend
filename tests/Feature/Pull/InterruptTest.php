<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * An update stopped by its time limit while git holds `index.lock`
 * (`git-lock-on-merge`, `pull_update_seconds = 2`) is recorded as
 * interrupted, with the commits it moved between, and Clarion removes
 * nothing. While the mark is set, a due pull runs only the consistency
 * check (no fetch); once the repository is consistent with whatever HEAD
 * is, the mark clears and the pull goes on in the same job.
 */
class InterruptTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        // The update limit is 2 s; fetch + update stays within pull_seconds,
        // and the claim outlives the job.
        config([
            'project-portfolio.pull_update_seconds' => 2,
            'project-portfolio.pull_fetch_seconds'  => 40,
            'project-portfolio.pull_seconds'        => 55,
            'project-portfolio.pull_claim_seconds'  => 120,
        ]);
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
    public function an_interrupted_update_is_reported_checked_without_a_fetch_and_cleared_once_consistent(): void
    {
        [$dir, $id, $from, $new] = $this->interrupted();

        // Later sweeps: not before the interval; at it, only the
        // consistency check runs, and the lock (still there) keeps the mark.
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $this->pullAfter(30);
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'nothing runs before the interval');

        $this->pullAfter(31);
        $this->assertNotSame([], $this->gitLog($dir), 'premise: the due job ran its check');
        $this->assertNotContains('fetch', $this->gitSubcommands($dir), 'the check-only job makes no fetch');
        $this->assertNotContains('merge', $this->gitSubcommands($dir), 'nor a merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result'], 'still not consistent: still interrupted');
        $this->assertNotNull($pull['pull_interrupted_at']);
        $this->assertFileExists($dir.'/.git/index.lock', 'Clarion removes nothing');
        $this->assertSame($from, $this->repos->head($dir));

        // The user removes the lock; the next due job finds it consistent,
        // clears the mark and pulls.
        unlink($dir.'/.git/index.lock');
        @unlink($this->repos->gitLoggingLog($dir));
        $this->pullAfter();

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame(self::pullSentence('pulled', ['n' => 2]), $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at'], 'the mark is cleared');
        $this->assertNull($pull['pull_update_from']);
        $this->assertNull($pull['pull_update_to']);
        $this->assertSame($new, $this->repos->head($dir), 'pulled in the same job');
        $this->assertSame(1, count(array_keys($this->gitSubcommands($dir), 'fetch', true)), 'one fetch, after the check');
    }

    #[Test]
    public function after_the_user_removes_the_lock_and_commits_the_mark_clears_and_the_pull_goes_on(): void
    {
        [$dir, $id, $from] = $this->interrupted();

        // The user removes the lock and commits a path the update does not
        // change: HEAD is neither `from` nor `to`.
        $this->repos->gitLogging($dir);
        unlink($dir.'/.git/index.lock');
        $mine = $this->repos->builder()->commit($dir, 'The user\'s own commit', ['user.txt' => "mine\n"]);
        $this->assertNotSame($from, $mine);
        @unlink($this->repos->gitLoggingLog($dir));

        $this->pullAfter();

        $subcommands = $this->gitSubcommands($dir);
        $fetchAt = array_search('fetch', $subcommands, true);
        $this->assertNotFalse($fetchAt, 'the pull went on to fetch');
        $this->assertContains('diff', array_slice($subcommands, 0, (int) $fetchAt), 'the consistency check ran before any fetch');

        $pull = $this->pullColumns($id);
        $this->assertNull($pull['pull_interrupted_at'], 'consistent with the user\'s HEAD: the mark is cleared');
        $this->assertSame('diverged', $pull['pull_result'], 'the user\'s commit and the upstream diverge');
        $this->assertSame(self::pullSentence('diverged', ['n' => 2, 'm' => 1]), $pull['pull_message']);
        $this->assertSame($mine, $this->repos->head($dir), 'the user\'s commit is kept as HEAD');
    }

    #[Test]
    public function a_modified_update_path_left_uncommitted_keeps_the_mark_and_fetches_nothing(): void
    {
        [$dir, $id, $from] = $this->interrupted();

        $this->repos->gitLogging($dir);
        unlink($dir.'/.git/index.lock');
        file_put_contents($dir.'/README.md', "the user's own edit\n");
        @unlink($this->repos->gitLoggingLog($dir));

        $this->pullAfter();

        $this->assertNotSame([], $this->gitLog($dir), 'premise: the due job ran its check');
        $this->assertNotContains('fetch', $this->gitSubcommands($dir), 'no fetch while not consistent');
        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result']);
        $this->assertNotNull($pull['pull_interrupted_at']);
        $this->assertSame($from, $this->repos->head($dir));
        $this->assertSame("the user's own edit\n", file_get_contents($dir.'/README.md'));
    }

    /**
     * A clone whose remote gained two commits changing README.md, added,
     * then pulled with `git-lock-on-merge`: the update is stopped at its
     * limit while index.lock is held. Asserts the interrupted state.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} dir, project id, from, to
     */
    private function interrupted(): array
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 2, ['README.md' => "pushed\n"]);
        $id = $this->addPullRepo($this->repos, $dir);
        $from = $this->repos->head($dir);
        $this->repos->lockOnMerge($dir, 600);

        $started = microtime(true);
        $at = $this->firstPull();
        $this->assertLessThan(2 + 5 + 10, microtime(true) - $started, 'the update limit stopped the merge');

        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result']);
        $this->assertSame(self::pullSentence('interrupted'), $pull['pull_message']);
        $this->assertNotNull($pull['pull_interrupted_at']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_interrupted_at'])->toDateTimeString());
        $this->assertSame($from, $pull['pull_update_from'], 'from is kept');
        $this->assertSame($new, $pull['pull_update_to'], 'to is kept');
        $this->assertSame(0, (int) $pull['pull_failures'], 'no back-off');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is released');
        $this->assertFileExists($dir.'/.git/index.lock', 'the lock git held is left untouched');
        $this->assertSame($from, $this->repos->head($dir), 'premise: the merge never moved HEAD');

        return [$dir, $id, $from, $new];
    }
}
