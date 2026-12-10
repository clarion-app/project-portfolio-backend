<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * One queued token, one pull (fast half; the real-engine proof forks
 * workers): on the database queue, worked one job at a time, a second
 * delivery of the same job (the same token) runs nothing and writes
 * nothing, and the sweep queues nothing while a token is present.
 */
class RedeliveryFastTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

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
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function a_second_delivery_of_the_same_job_runs_nothing_and_writes_nothing(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 2);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->queueFirstPull();
        $token = $this->pullColumns($id)['pull_queued_token'];
        $this->assertNotNull($token, 'premise: the sweep set the token');

        // While the token is present the sweep queues nothing more.
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'the sweep queues nothing while a token is present');
        $this->assertSame($token, $this->pullColumns($id)['pull_queued_token'], 'the token is unchanged');

        // The same job delivered twice.
        $job = (array) DB::table('jobs')->first();
        unset($job['id']);
        DB::table('jobs')->insert($job);
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: two deliveries of one job');

        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        $this->workQueueOnce();
        $afterFirst = $this->pullColumns($id);
        $this->assertSame('pulled', $afterFirst['pull_result']);
        $this->assertSame($new, $this->repos->head($dir));
        $gitAfterFirst = $this->gitLog($dir);

        $this->workQueueOnce();
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: both deliveries were taken');
        $this->assertSame($afterFirst, $this->pullColumns($id), 'the second delivery writes nothing');
        $this->assertSame($gitAfterFirst, $this->gitLog($dir), 'the second delivery starts no git process');
        $this->assertSame(1, count(array_keys($this->gitSubcommands($dir), 'fetch', true)), 'one fetch');
        $this->assertNoFailedJobs();
    }
}
