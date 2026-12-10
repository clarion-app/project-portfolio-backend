<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\RecordingMultiChain;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * With pulling on for the node, figures changed only by a fetch (ahead
 * and behind, the head and branch unchanged) are shared at most once an
 * hour, like any other coalescible change, while the holding node shows
 * the pull's own ahead, behind and fetched time at once. A fast-forward
 * (a new head) is shared at once.
 *
 * With pulling off for the node, the scan shares an ahead/behind change
 * at once, exactly as before pulling existed, and descriptions and notes
 * behave as before.
 *
 * Each case first opens the hour with a coalescible change of its own (an
 * uncommitted file), so a second coalescible change inside the hour is
 * the one being decided.
 */
class FetchOnlyCoalescingTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;

    private PullRepoBuilder $repos;

    private RecordingMultiChain $bridge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        try {
            Carbon::setTestNow();
            $this->stopStandIns();
            $this->repos->cleanup();
            $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function a_diverged_pull_changing_only_behind_is_shared_after_the_hour_and_shown_here_at_once(): void
    {
        [$dir, $id, $pusher] = $this->added();
        $this->repos->builder()->commit($dir, 'Local work', ['local.txt' => "l\n"]);
        $this->scanAt(null, $id);
        $this->assertSame([1, 0], $this->storedFigures($id), 'premise: ahead 1, shared');

        $opened = $this->openTheHour($dir, $id);
        $this->repos->pushCommits($pusher, 2);
        $this->pullNowAndCheck($id, $opened->copy()->addMinutes(10));
        $this->assertSame('diverged', $this->pullColumns($id)['pull_result'], 'premise: diverged');

        $this->assertHeldThenShared($id, $opened, [1, 2]);
    }

    #[Test]
    public function an_up_to_date_pull_whose_tracking_ref_moved_is_shared_after_the_hour_and_shown_here_at_once(): void
    {
        [$dir, $id] = $this->added();
        $this->repos->builder()->commit($dir, 'Local work', ['local.txt' => "l\n"]);
        $this->scanAt(null, $id);
        $this->assertSame([1, 0], $this->storedFigures($id), 'premise: ahead 1, shared');

        $opened = $this->openTheHour($dir, $id);
        // The local commit reaches the remote from elsewhere (the tracking ref here is still behind it).
        $this->pushFrom($dir, 'HEAD');
        $this->pullNowAndCheck($id, $opened->copy()->addMinutes(10));
        $this->assertSame('up_to_date', $this->pullColumns($id)['pull_result'], 'premise: up to date');

        $this->assertHeldThenShared($id, $opened, [0, 0]);
    }

    #[Test]
    public function an_ahead_pull_whose_tracking_ref_moved_is_shared_after_the_hour_and_shown_here_at_once(): void
    {
        [$dir, $id] = $this->added();
        $this->repos->builder()->commit($dir, 'Local one', ['one.txt' => "1\n"]);
        $this->repos->builder()->commit($dir, 'Local two', ['two.txt' => "2\n"]);
        $this->scanAt(null, $id);
        $this->assertSame([2, 0], $this->storedFigures($id), 'premise: ahead 2, shared');

        $opened = $this->openTheHour($dir, $id);
        $this->pushFrom($dir, 'HEAD~1');
        $this->pullNowAndCheck($id, $opened->copy()->addMinutes(10));
        $this->assertSame('ahead', $this->pullColumns($id)['pull_result'], 'premise: ahead');

        $this->assertHeldThenShared($id, $opened, [1, 0]);
    }

    #[Test]
    public function a_fast_forward_is_shared_at_once_inside_the_hour(): void
    {
        [$dir, $id, $pusher] = $this->added();
        $opened = $this->openTheHour($dir, $id);
        $new = $this->repos->pushCommits($pusher, 1);
        $published = $this->projectPublishes();

        $this->pullNowAndCheck($id, $opened->copy()->addMinutes(10));
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled');

        $this->assertGreaterThan($published, $this->projectPublishes(), 'the new head is shared at once');
        $this->assertSame($new, $this->repos->head($dir), 'premise: fast-forwarded');
        $last = $this->bridge->payloadsFor('project_portfolio_projects');
        $this->assertSame('Pushed commit 1', end($last)['tableData']['git_last_commit_subject'] ?? null, 'the shared record names the pulled commit');
        $this->assertSame([0, 0], $this->storedFigures($id));
    }

    #[Test]
    public function with_pulling_off_for_the_node_an_ahead_behind_change_from_the_users_own_fetch_is_shared_at_once(): void
    {
        config(['project-portfolio.pull_enabled' => false]);
        try {
            [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('A note.')]);
            [$dir, $id, $pusher] = $this->added();
            $this->describedFirst($id, $s);

            $opened = $this->openTheHour($dir, $id);
            $this->repos->pushCommits($pusher, 1);
            $fetch = $this->repos->plainGit($dir, ['fetch', '-q', 'origin']);
            $this->assertTrue($fetch->isSuccessful(), 'premise: the user\'s own fetch: '.$fetch->getErrorOutput());
            $published = $this->projectPublishes();

            $this->scanAt($opened->copy()->addMinutes(20), $id);
            $this->assertGreaterThan($published, $this->projectPublishes(), 'the scan shares the change at once');
            $this->assertSame([0, 1], $this->lastPublishedFigures(), 'the shared figures are the new ones');
            $this->assertSame([0, 1], $this->storedFigures($id));

            $pull = $this->shownPull($id);
            $this->assertSame('off_node', $pull['state']);
            $this->pullAfter();
            $this->assertSame(0, $this->queuedPullJobs(), 'the pull sweep queues nothing');

            // Descriptions and notes as before: one note for the changes.
            $this->repos->builder()->commit($dir, 'Local change', ['local.txt' => "l\n"]);
            $this->assertSame('queued', $this->scanAndNote($id));
            $this->assertCount(1, self::noteRequests($s), 'one note request');
            $this->assertCount(2, $s->requests(), 'one description and one note request in all');
            $this->assertCount(1, $this->notesOf($id));
        } finally {
            config(['project-portfolio.pull_enabled' => true]);
        }
    }

    // ------------------------------------------------------------------

    /**
     * A clone of a fresh remote, added and checked (the first check is
     * shared). The recording bridge starts here, after any model server
     * a test registers (llm-client's servers are not bridged here).
     * Returns the directory, the project id and a pusher.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function added(): array
    {
        $this->bridge = $this->enableRecordingBridge();
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->assertGreaterThan(0, $this->projectPublishes(), 'premise: the add and the first check are shared');

        return [$dir, $id, $pusher];
    }

    /**
     * An uncommitted file, seen by a scan 20 minutes on: a coalescible
     * change shared at once, which opens the hour. Returns its time.
     */
    private function openTheHour(string $dir, string $id): Carbon
    {
        $at = Carbon::now('UTC')->addMinutes(20)->startOfSecond();
        file_put_contents($dir.'/work.txt', 'work');
        touch($dir.'/work.txt', $at->getTimestamp());
        $published = $this->projectPublishes();
        $this->scanAt($at, $id);
        $this->assertGreaterThan($published, $this->projectPublishes(), 'premise: the first coalescible change is shared');
        $this->assertNotNull($this->locationRow($id)['coalesced_publish_at'], 'premise: the hour is open');

        return $at;
    }

    /**
     * At $at: Pull now over HTTP, the job through the queue, then a scan
     * sweep a minute later, which must check the project (the pull made it
     * due).
     */
    private function pullNowAndCheck(string $id, Carbon $at): void
    {
        Carbon::setTestNow($at);
        $this->postPullNow($id)->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();
        $this->assertNull($this->pullColumns($id)['pull_attempt_id'], 'premise: the pull finished');
        $this->scanAt($at->copy()->addMinute(), $id);
    }

    /**
     * The pull's figures are shown here at once; the shared figures keep
     * their old values until the hour has passed since $opened, then the
     * first check after it shares $figures ([ahead, behind]).
     */
    private function assertHeldThenShared(string $id, Carbon $opened, array $figures): void
    {
        $pull = $this->shownPull($id);
        $this->assertSame($figures[0], $pull['ahead'], 'the pull\'s ahead is shown here at once');
        $this->assertSame($figures[1], $pull['behind'], 'the pull\'s behind is shown here at once');
        $this->assertNotNull($pull['fetched_at'], 'the fetched time is shown here at once');

        $published = $this->projectPublishes();
        $before = $this->storedFigures($id);
        $this->assertNotSame($figures, $before, 'the figures changed only by the fetch are not shared inside the hour');

        $this->scanAt($opened->copy()->addMinutes(40), $id);
        $this->assertSame($published, $this->projectPublishes(), 'still held at a later check inside the hour');
        $this->assertSame($before, $this->storedFigures($id));

        $this->scanAt($opened->copy()->addMinutes(61), $id);
        $this->assertGreaterThan($published, $this->projectPublishes(), 'shared by the first check after the hour');
        $this->assertSame($figures, $this->lastPublishedFigures());
        $this->assertSame($figures, $this->storedFigures($id));
        $this->assertNoFailedJobs();
    }

    /** Push $rev of $dir to the remote's main with plain git (the remote moves without this clone's fetch). */
    private function pushFrom(string $dir, string $rev): void
    {
        $push = $this->repos->plainGit($dir, ['push', '-q', 'origin', $rev.':refs/heads/main']);
        $this->assertTrue($push->isSuccessful(), 'premise: pushed: '.$push->getErrorOutput());
        // A push updates the pushing clone's own tracking ref; put it back,
        // so only the pull's fetch moves it.
        $back = $this->repos->plainGit($dir, ['update-ref', 'refs/remotes/origin/main', 'HEAD~'.($rev === 'HEAD' ? '1' : '2')]);
        $this->assertTrue($back->isSuccessful(), 'premise: the tracking ref is back where it was');
    }

    /** The number of project records shared so far. */
    private function projectPublishes(): int
    {
        return count($this->bridge->payloadsFor('project_portfolio_projects'));
    }

    /** [git_ahead, git_behind] of the last shared project record. */
    private function lastPublishedFigures(): array
    {
        $payloads = $this->bridge->payloadsFor('project_portfolio_projects');
        $this->assertNotEmpty($payloads, 'something was shared');
        $last = end($payloads);

        return [$last['tableData']['git_ahead'] ?? null, $last['tableData']['git_behind'] ?? null];
    }

    /** [git_ahead, git_behind] of the project record as stored (the shared facts). */
    private function storedFigures(string $id): array
    {
        $row = DB::table('project_portfolio_projects')->where('id', $id)->first(['git_ahead', 'git_behind']);
        $this->assertNotNull($row, 'the record exists');

        return [$row->git_ahead === null ? null : (int) $row->git_ahead, $row->git_behind === null ? null : (int) $row->git_behind];
    }
}
