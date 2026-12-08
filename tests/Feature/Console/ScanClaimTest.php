<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-C3 (first part): the add's queued job and a due sweep result in one
 * check (the wrapper log has one status call); a held unexpired claim is
 * skipped by the sweep; an expired claim is retaken.
 */
class ScanClaimTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    /** The wrapper log paths this test reads, removed in tearDown. */
    private array $logPaths = [];

    /** The wrapper logs present before the test; any other one is this test's and removed in tearDown. */
    private array $logsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->logsBefore = glob('/tmp/pp-git-logging-*.log') ?: [];
        $this->allowRoots($this->fixtures->root());
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        // A call made from a directory the test did not remember (the
        // wrapper derives the log name from its working directory).
        foreach (array_diff(glob('/tmp/pp-git-logging-*.log') ?: [], $this->logsBefore) as $log) {
            @unlink($log);
        }
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_the_adds_queued_job_and_a_due_sweep_result_in_one_check(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $id = $this->add($dir); // queues the check job
        $this->makeDue($id);
        $this->rememberLog($dir);

        $this->workQueueOnce(); // the job checks it (sets next_check_at to the future)
        $this->runScan(); // the sweep: the location is no longer due, so it skips it

        $this->assertSame(1, $this->statusCalls($dir), 'the job and the due sweep result in one check (one status call)');
    }

    public function test_a_held_unexpired_claim_is_skipped_by_the_sweep(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $id = $this->add($dir);
        $this->makeDue($id);
        $this->rememberLog($dir);
        $other = (string) Str::uuid();
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->update([
            'claim_token'   => $other,
            'claimed_until' => Carbon::now('UTC')->addSeconds(60)->toDateTimeString(),
        ]);

        $this->runScan();

        $row = $this->locationRow($id);
        $this->assertSame($other, $row['claim_token'], 'the held claim is untouched (not overwritten)');
        $this->assertNull($row['last_checked_at'], 'no check ran');
        $this->assertWrapperLogEmpty($dir, 'git is never started');
    }

    public function test_an_expired_claim_is_retaken(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $id = $this->add($dir);
        $this->makeDue($id);
        $other = (string) Str::uuid();
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->update([
            'claim_token'   => $other,
            'claimed_until' => Carbon::now('UTC')->subSeconds(60)->toDateTimeString(), // expired
        ]);

        $this->runScan();

        $row = $this->locationRow($id);
        $this->assertNull($row['claim_token'], 'the expired claim is retaken and released after the check');
        $this->assertNotNull($row['last_checked_at'], 'the check ran (the expired claim was retaken)');
    }

    // ------------------------------------------------------------------
    // Q-C3 rest (T079): check now on a due project, paused not checked,
    // resume checks now.

    public function test_check_now_on_a_due_project_results_in_one_check(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check (the queue is now empty)
        $this->makeDue($id);
        $this->rememberLog($dir);
        @unlink($this->logPathFor($dir)); // fresh log (the add's check already wrote to it)

        $this->actingAs($user)->post($this->api('/projects/'.$id.'/check')); // check now (queues a job, due now)
        $this->workQueueOnce(); // the job checks it
        $this->runScan(); // the sweep: the location is no longer due, so it skips it

        $this->assertSame(1, $this->statusCalls($dir), 'check now on a due project results in one check (one status call)');
    }

    public function test_a_paused_project_is_not_checked_by_the_sweep_or_the_job(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);
        $this->makeDue($id);
        $this->rememberLog($dir);
        @unlink($this->logPathFor($dir)); // fresh log

        $this->runScan(); // the sweep: the project is paused, so it is not a candidate
        CheckProjectJob::dispatch($id);
        $this->workQueueOnce(); // the job: the project is paused, so it returns without checking

        $this->assertWrapperLogEmpty($dir, 'a paused project is not checked by the sweep or the job (git is never started)');
    }

    public function test_resume_checks_now(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);
        $this->rememberLog($dir);
        @unlink($this->logPathFor($dir)); // fresh log

        $this->actingAs($user)->post($this->api('/projects/'.$id.'/resume')); // resume (queues a job, due now)
        $this->workQueueOnce(); // the job checks it

        $this->assertSame(1, $this->statusCalls($dir), 'resume checks now (one status call)');
    }

    // ------------------------------------------------------------------

    /** Make the given location (on node A) due (next_check_at in the past, claim free). */
    private function makeDue(string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }

    private function rememberLog(string $dir): void
    {
        $this->logPaths[] = $this->logPathFor($dir);
    }

    /** The wrapper log for a call whose cwd is $cwd (the fallback derives it from $PWD). */
    private function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    /** The number of `status` calls in the wrapper log for $dir. */
    private function statusCalls(string $dir): int
    {
        $log = $this->logPathFor($dir);
        $content = is_file($log) ? (string) file_get_contents($log) : '';

        return substr_count($content, 'status --porcelain');
    }

    private function assertWrapperLogEmpty(string $dir, string $message): void
    {
        $log = $this->logPathFor($dir);
        $this->assertFalse(is_file($log) && filesize($log) > 0, $message);
    }
}
