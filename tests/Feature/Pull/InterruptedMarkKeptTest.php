<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The interrupted mark clears only when a check finds the repository
 * consistent (spec FR-021): a due job for an interrupted project that ends
 * without that check (the project paused as the job claims it, or its
 * lease lapsing while it checks) keeps the mark and the commits the check
 * needs, so the next due job still runs the check alone and fetches
 * nothing while the user's half-updated file is there.
 *
 * Every history is made by real pulls through the sweep and the queue; the
 * interruption is `git-lock-on-merge` at the update limit.
 */
class InterruptedMarkKeptTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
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
    public function paused_as_its_check_only_job_claims_it_keeps_the_mark_and_the_next_due_job_still_fetches_nothing(): void
    {
        [$dir, $id, $from, $new] = $this->interruptedAndLeftHalfDone();
        $owner = $this->ownerOf($id);

        // The user pauses the project just as the due check-only job has
        // claimed it: the job's gate stops it before any check.
        $during = $this->duringThePull($id, function () use ($owner, $id): void {
            $this->actingAs($owner)->postJson($this->api('/projects/'.$id.'/pause'))->assertStatus(200);
        });
        $this->pullAfter();
        $this->assertRanDuringThePull($during);
        $this->assertNotContains('fetch', $this->gitSubcommands($dir, allowEmpty: true), 'premise: nothing was fetched');

        $pull = $this->pullColumns($id);
        $this->assertNotNull($pull['pull_interrupted_at'], 'no check found it consistent: the mark stays');
        $this->assertSame($from, $pull['pull_update_from'], 'from is kept for the next check');
        $this->assertSame($new, $pull['pull_update_to'], 'to is kept for the next check');
        $this->assertSame('interrupted', $pull['pull_result'], 'the result still says interrupted');
        $this->assertSame(self::pullSentence('interrupted'), $pull['pull_message']);
        $this->assertNull($pull['pull_attempt_id'], 'the lease is released');

        // Resumed: the next due job runs the check alone, which still finds
        // the user's edit on an update path.
        $this->actingAs($owner)->postJson($this->api('/projects/'.$id.'/resume'))->assertStatus(202);
        $this->assertStillInterruptedAfterTheNextDueJob($dir, $id, $from);
    }

    #[Test]
    public function a_lease_that_lapses_while_the_check_only_job_checks_keeps_the_commits_the_next_check_needs(): void
    {
        [$dir, $id, $from, $new] = $this->interruptedAndLeftHalfDone();

        // The check-only job's lease lapses while it is still in phase
        // `checking` (its worker counts as gone): the sweep ends the lease.
        $claimSeconds = (int) config('project-portfolio.pull_claim_seconds');
        $lapse = new \stdClass();
        $during = $this->duringThePull($id, function () use ($claimSeconds, $lapse): void {
            $lapse->at = Carbon::now('UTC')->addSeconds($claimSeconds + 1)->startOfSecond();
            Carbon::setTestNow($lapse->at);
            $this->assertSame(0, Artisan::call('project-portfolio:pull'), 'the pull sweep exits 0');
        });
        $this->pullAfter();
        $this->assertRanDuringThePull($during);

        $pull = $this->pullColumns($id);
        $this->assertSame(
            $lapse->at->toDateTimeString(),
            Carbon::parse($pull['pull_result_at'])->toDateTimeString(),
            'premise: the sweep ended the lapsed lease (the job\'s own late write was discarded)'
        );
        $this->assertNull($pull['pull_attempt_id']);
        $this->assertSame('interrupted', $pull['pull_result'], 'not yet found consistent: still interrupted, not pull_failed');
        $this->assertSame(self::pullSentence('interrupted'), $pull['pull_message']);
        $this->assertNotNull($pull['pull_interrupted_at'], 'the mark stays');
        $this->assertSame($from, $pull['pull_update_from'], 'from is kept for the next check');
        $this->assertSame($new, $pull['pull_update_to'], 'to is kept for the next check');

        $this->assertStillInterruptedAfterTheNextDueJob($dir, $id, $from);
    }

    /** The next due job runs the consistency check alone: no fetch, no merge, still interrupted, the user's bytes kept. */
    private function assertStillInterruptedAfterTheNextDueJob(string $dir, string $id, string $from): void
    {
        @unlink($this->repos->gitLoggingLog($dir));
        $this->pullAfter();

        $this->assertNotSame([], $this->gitLog($dir), 'premise: the due job ran');
        $this->assertNotContains('fetch', $this->gitSubcommands($dir), 'no fetch while the repository is not consistent');
        $this->assertNotContains('merge', $this->gitSubcommands($dir), 'no merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result']);
        $this->assertNotNull($pull['pull_interrupted_at']);
        $this->assertSame($from, $this->repos->head($dir));
        $this->assertSame("the user's own edit\n", file_get_contents($dir.'/README.md'), 'the user\'s bytes are kept');
        $this->assertSame('interrupted', $this->shownPull($id)['state']);
    }

    /**
     * A clone whose remote gained two commits changing README.md, pulled
     * with `git-lock-on-merge` so the update is stopped at its limit while
     * index.lock is held (interrupted). Then "the user" removes the lock
     * and leaves their own edit on README.md: still not consistent.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} dir, project id, from, to
     */
    private function interruptedAndLeftHalfDone(): array
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 2, ['README.md' => "pushed\n"]);
        $id = $this->addPullRepo($this->repos, $dir);
        $from = $this->repos->head($dir);
        $this->repos->lockOnMerge($dir, 600);

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result'], 'premise: the update was interrupted');
        $this->assertNotNull($pull['pull_interrupted_at']);
        $this->assertSame($from, $pull['pull_update_from']);
        $this->assertSame($new, $pull['pull_update_to']);

        unlink($dir.'/.git/index.lock');
        file_put_contents($dir.'/README.md', "the user's own edit\n");
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        return [$dir, $id, $from, $new];
    }
}
