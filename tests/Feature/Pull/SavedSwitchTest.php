<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\SavesNodeSettings;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Pulling turned off for the node by a saved setting, while a pull is in
 * its fetch: the pull reads the setting again before it updates, so it
 * ends `stopped` and changes nothing beyond the fetch records, and the
 * next sweep queues nothing. With nothing saved meanwhile, the same pull
 * completes.
 *
 * Driven through the pull sweep and the database queue, with the fetch
 * held by the slow-fetch git stand-in; the save happens at the pull's
 * first query after the fetch started.
 */
class SavedSwitchTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use SavesNodeSettings;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        config(['project-portfolio.pull_enabled' => true]);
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
    public function pulling_saved_off_while_the_pull_is_in_its_fetch_stops_it_before_the_update(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $this->repos->slowFetch($dir, 0.2);
        $before = PullSnapshot::take($dir);

        $during = $this->afterTheFetchStarts($this->repos, $dir, function (): void {
            $this->saveNodeSettings(['pull_enabled' => false]);
        });
        $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $pull = $this->pullColumns($id);
        $this->assertSame('stopped', $pull['pull_result']);
        $this->assertSame(self::pullSentence('stopped'), $pull['pull_message']);
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main', 'nothing changed beyond the fetch records');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertSame('off_node', $this->shownPull($id)['state']);

        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $this->pullAfter();
        $this->assertSame(0, DB::table('jobs')->count(), 'no further pull is queued');
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'no git process ran');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function pulling_saved_off_on_the_screen_while_the_pull_is_in_its_fetch_stops_it_before_the_update(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $this->repos->slowFetch($dir, 0.2);
        $before = PullSnapshot::take($dir);
        $saver = $this->makeUser();
        $answer = new \stdClass();

        $during = $this->afterTheFetchStarts($this->repos, $dir, function () use ($saver, $answer): void {
            $response = $this->actingAs($saver)->putJson($this->api('/settings/node/pull_enabled'), ['value' => false]);
            $answer->status = $response->status();
            $answer->source = $response->json('pull_enabled.source');
        });
        $this->firstPull();

        $this->assertRanDuringThePull($during);
        $this->assertSame(200, $answer->status ?? null, 'the save over HTTP was answered 200');
        $this->assertSame('settings', $answer->source, 'pulling is saved off');
        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $pull = $this->pullColumns($id);
        $this->assertSame('stopped', $pull['pull_result']);
        $this->assertSame(self::pullSentence('stopped'), $pull['pull_message']);
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main', 'nothing changed beyond the fetch records');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertSame('off_node', $this->shownPull($id)['state']);

        $this->pullAfter();
        $this->assertSame(0, DB::table('jobs')->count(), 'no further pull is queued');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function with_nothing_saved_during_the_fetch_the_pull_completes(): void
    {
        [$dir, $id, $from] = $this->cloneWithCommitWaiting();
        $this->repos->slowFetch($dir, 0.2);

        $this->firstPull();

        $this->assertNotSame([], $this->repos->slowFetchLog($dir), 'premise: the fetch ran');
        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertNotSame($from, $this->repos->head($dir), 'the branch moved');
        $this->assertNull($this->nodeSettingsRow(), 'nothing was saved');
        $this->assertNoFailedJobs();
    }

    /**
     * A clone with one pushed commit waiting, added and checked. Returns
     * the directory, the project id and its head.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function cloneWithCommitWaiting(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($this->repos->pusher($bare), 1);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id, $this->repos->head($dir)];
    }
}
