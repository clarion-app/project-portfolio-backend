<?php

namespace Tests\Feature\Scan;

use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Http\Concerns\AddRefusals;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The `CheckProjectJob` guards and the check's bookkeeping, driven through
 * the real queue (a job is dispatched and `queue:work --once` takes it).
 * The job does nothing (no git is started, the claim is untouched) when the
 * node id is null, the project is gone or paused, the location is absent,
 * or the claim is held by an unexpired other token; after a check the claim
 * is released and the check times are set; and a second check with no
 * change in the bridged values publishes nothing.
 */
class CheckJobTest extends TestCase
{
    use AddRefusals;
    use ScanChecks;

    private ProjectFixtures $fixtures;

    /** The wrapper log paths this test reads, removed in tearDown. */
    private array $logPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_the_job_does_nothing_when_the_node_id_is_null(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $user = $this->makeUser();
        $this->allowRoots($dir);
        $this->pointGitAtTheLoggingWrapper($dir);
        $id = $this->seedAdded($dir, $user->id);

        $this->asNode('');
        CheckProjectJob::dispatch($id);
        $this->workQueueOnce();

        $this->assertWrapperLogEmpty($dir);
        $row = $this->locationRow($id);
        $this->assertNull($row['claim_token'], 'the claim is untouched');
        $this->assertNull($row['last_checked_at'], 'no check ran');
    }

    public function test_the_job_does_nothing_when_the_project_is_gone(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $user = $this->makeUser();
        $this->allowRoots($dir);
        $this->pointGitAtTheLoggingWrapper($dir);
        $id = $this->seedAdded($dir, $user->id);
        DB::table('project_portfolio_projects')->where('id', $id)->update(['deleted_at' => now()->toDateTimeString()]);

        CheckProjectJob::dispatch($id);
        $this->workQueueOnce();

        $this->assertWrapperLogEmpty($dir);
        $row = $this->locationRow($id);
        $this->assertNull($row['claim_token'], 'the claim is untouched');
        $this->assertNull($row['last_checked_at'], 'no check ran');
    }

    public function test_the_job_does_nothing_when_the_project_is_paused(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $user = $this->makeUser();
        $this->allowRoots($dir);
        $this->pointGitAtTheLoggingWrapper($dir);
        $id = $this->seedAdded($dir, $user->id);
        DB::table('project_portfolio_projects')->where('id', $id)->update(['paused' => 1]);

        CheckProjectJob::dispatch($id);
        $this->workQueueOnce();

        $this->assertWrapperLogEmpty($dir);
        $row = $this->locationRow($id);
        $this->assertNull($row['claim_token'], 'the claim is untouched');
        $this->assertNull($row['last_checked_at'], 'no check ran');
    }

    public function test_the_job_does_nothing_when_the_location_is_absent(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $user = $this->makeUser();
        $this->allowRoots($dir);
        $this->pointGitAtTheLoggingWrapper($dir);
        $id = $this->seedAdded($dir, $user->id);
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->delete();

        CheckProjectJob::dispatch($id);
        $this->workQueueOnce();

        $this->assertWrapperLogEmpty($dir);
        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'the location row is gone');
    }

    public function test_the_job_does_nothing_when_the_claim_is_held_by_an_unexpired_other_token(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $user = $this->makeUser();
        $this->allowRoots($dir);
        $this->pointGitAtTheLoggingWrapper($dir);
        $id = $this->seedAdded($dir, $user->id);
        $other = (string) Str::uuid();
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->update([
            'claim_token'   => $other,
            'claimed_until' => now()->addSeconds(60)->toDateTimeString(),
        ]);

        CheckProjectJob::dispatch($id);
        $this->workQueueOnce();

        $this->assertWrapperLogEmpty($dir);
        $row = $this->locationRow($id);
        $this->assertSame($other, $row['claim_token'], 'the other claim is untouched (not overwritten)');
        $this->assertNull($row['last_checked_at'], 'no check ran');
    }

    public function test_after_the_check_the_claim_is_released_and_the_check_times_are_set(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $this->allowRoots($dir);
        $this->add($dir);

        $this->workQueueOnce();

        $row = $this->locationRow($this->lastProjectId);
        $this->assertNull($row['claim_token'], 'the claim is released after the check');
        $this->assertNull($row['claimed_until'], 'the claim is released after the check');
        $this->assertNotNull($row['last_checked_at']);
        $this->assertNotNull($row['last_success_at']);
        if ($row['check_requested_at'] !== null) {
            $this->assertLessThan($row['last_checked_at'], $row['check_requested_at'], 'check_requested_at is cleared or older than last_checked_at');
        }
        $next = strtotime((string) $row['next_check_at']);
        $this->assertGreaterThan(time() + 14 * 60, $next, 'next_check_at is now + the scan interval');
        $this->assertLessThan(time() + 16 * 60, $next, 'next_check_at is now + the scan interval');
    }

    public function test_a_second_check_with_no_change_in_bridged_values_publishes_nothing(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('plain');
        $this->allowRoots($dir);
        $this->add($dir);

        $this->workQueueOnce(); // the first check
        $afterFirst = count($bridge->published);
        $this->assertGreaterThan(1, $afterFirst, 'the first check publishes the facts (the add published 1)');

        CheckProjectJob::dispatch($this->lastProjectId);
        $this->workQueueOnce(); // the second check

        $this->assertSame($afterFirst, count($bridge->published), 'a check with no change in the bridged values publishes nothing');
    }

    // ------------------------------------------------------------------

    private function pointGitAtTheLoggingWrapper(string $dir): void
    {
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
        $this->logPaths[] = $this->logPathFor($dir);
    }

    /** The wrapper log for a call whose cwd is $cwd (the fallback derives it from $PWD). */
    private function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    private function assertWrapperLogEmpty(string $dir): void
    {
        $log = $this->logPathFor($dir);
        $this->assertFalse(is_file($log) && filesize($log) > 0, 'no git process may start (the wrapper log is empty)');
    }
}
