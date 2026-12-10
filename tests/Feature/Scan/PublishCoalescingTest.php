<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\PullRepoBuilder;
use Tests\TestCase;

/**
 * Q-B2: coalesced writes (R3, R6, FR-045), driven through `runScan()`
 * with `enableRecordingBridge()` and `Carbon::setTestNow`. A coalescible
 * difference (an uncommitted-only change, or a plain listing change) is
 * saved at most once per hour: the first is published, a second within
 * the hour is held (no item, the fingerprints left at their old values),
 * and it is published by the first check at or after the hour. A change
 * reverted within the hour nets to no publish. A new commit or a branch
 * switch (not coalescible) publishes at once, even inside the hour.
 * Plain-directory changes coalesce the same way. A commit ageing out of
 * the 7-day window publishes the count once, then nothing on later
 * unchanged checks. A simulated day of edits every 15 minutes publishes
 * at most 24 times.
 */
class PublishCoalescingTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_two_uncommitted_only_edits_20_minutes_apart_publish_once_hold_then_publish_after_the_hour(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir); // the first check (not a coalesced save)
        $published = count($bridge->published);
        $this->assertGreaterThan(0, $published, 'the add and the first check publish');
        $this->assertNull($this->locationRow($this->lastProjectId)['coalesced_publish_at'], 'the first check leaves coalesced_publish_at null');

        // Edit 1: a coalescible change. coalesced_publish_at is null, so it
        // is saved (published) and sets coalesced_publish_at.
        $t1 = Carbon::now('UTC')->addMinutes(20);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/work.txt', 'v1');
        $this->runScan();
        $this->assertGreaterThan($published, count($bridge->published), 'the first coalescible change is published');
        $this->assertNotNull($this->locationRow($this->lastProjectId)['coalesced_publish_at'], 'the save sets coalesced_publish_at');
        $fingerprintAfterFirst = $this->locationRow($this->lastProjectId)['fingerprint'];

        // Edit 2, 20 minutes later (inside the hour): held (no item, the
        // fingerprints left at their old values).
        $t2 = $t1->copy()->addMinutes(20);
        Carbon::setTestNow($t2);
        // The real clock may not have advanced a second since edit 1, so the
        // file's mtime is set to the test clock: the edit must be visible to
        // the stat-based uncommitted fingerprint.
        file_put_contents($dir.'/work.txt', 'v2');
        touch($dir.'/work.txt', $t2->getTimestamp());
        $this->runScan();
        $this->assertSame($published + 1, count($bridge->published), 'the second change inside the hour is held (no item)');
        $this->assertSame($fingerprintAfterFirst, $this->locationRow($this->lastProjectId)['fingerprint'], 'the held change leaves the fingerprint at its old value');

        // The first check at or after the hour publishes the held change.
        $t3 = $t1->copy()->addMinutes(61);
        Carbon::setTestNow($t3);
        $this->runScan();
        $this->assertGreaterThan($published + 1, count($bridge->published), 'the held change is published by the first check at or after the hour');
    }

    public function test_an_edit_reverted_within_an_hour_publishes_nothing(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir); // clean baseline
        $published = count($bridge->published);

        // An edit appears (a coalescible change, published; sets the hour).
        $t1 = Carbon::now('UTC')->addMinutes(20);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/work.txt', 'work');
        $this->runScan();
        $this->assertGreaterThan($published, count($bridge->published), 'the edit is published');

        // The edit is reverted inside the hour: the clean state differs from
        // the stored (edited) state, but the difference is coalescible and
        // inside the hour, so it is held (nothing published).
        $t2 = $t1->copy()->addMinutes(20);
        Carbon::setTestNow($t2);
        unlink($dir.'/work.txt');
        $this->runScan();
        $this->assertSame($published + 1, count($bridge->published), 'a change reverted within the hour publishes nothing');
    }

    public function test_a_new_commit_publishes_at_once_inside_the_hour(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        // A coalescible change first, to open the hour.
        $t1 = Carbon::now('UTC')->addMinutes(20);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/work.txt', 'work');
        $this->runScan();
        $published = count($bridge->published);
        $this->assertNotNull($this->locationRow($this->lastProjectId)['coalesced_publish_at'], 'the coalescible change opens the hour');

        // A new commit 20 minutes later (inside the hour): not coalescible,
        // so it publishes at once.
        $t2 = $t1->copy()->addMinutes(20);
        Carbon::setTestNow($t2);
        file_put_contents($dir.'/next.txt', 'next');
        $this->commitAt($dir, 'next', $this->iso($t2));
        $this->runScan();
        $this->assertGreaterThan($published, count($bridge->published), 'a new commit publishes at once, even inside the hour');
    }

    public function test_a_branch_switch_publishes_at_once_inside_the_hour(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->branch($dir, 'other');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        // A coalescible change first, to open the hour.
        $t1 = Carbon::now('UTC')->addMinutes(20);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/work.txt', 'work');
        $this->runScan();
        $published = count($bridge->published);
        $this->assertNotNull($this->locationRow($this->lastProjectId)['coalesced_publish_at'], 'the coalescible change opens the hour');

        // A branch switch 20 minutes later (inside the hour): not
        // coalescible, so it publishes at once.
        $t2 = $t1->copy()->addMinutes(20);
        Carbon::setTestNow($t2);
        $this->fixtures->checkout($dir, 'other');
        $this->runScan();
        $this->assertGreaterThan($published, count($bridge->published), 'a branch switch publishes at once, even inside the hour');
    }

    public function test_plain_directory_changes_coalesce_the_same_way(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/a.txt', 'a');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);
        $published = count($bridge->published);
        $this->assertGreaterThan(0, $published, 'the add and the first check publish');

        // A listing change (a coalescible change for a plain directory),
        // published and opening the hour.
        $t1 = Carbon::now('UTC')->addMinutes(20);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/b.txt', 'b');
        $this->runScan();
        $this->assertGreaterThan($published, count($bridge->published), 'the first plain listing change is published');
        $fingerprintAfterFirst = $this->locationRow($this->lastProjectId)['fingerprint'];

        // A second listing change inside the hour: held.
        $t2 = $t1->copy()->addMinutes(20);
        Carbon::setTestNow($t2);
        file_put_contents($dir.'/c.txt', 'c');
        $this->runScan();
        $this->assertSame($published + 1, count($bridge->published), 'the second plain change inside the hour is held (no item)');
        $this->assertSame($fingerprintAfterFirst, $this->locationRow($this->lastProjectId)['fingerprint'], 'the held change leaves the fingerprint at its old value');
    }

    public function test_a_commit_aging_out_of_the_7_day_window_publishes_once_then_nothing(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo', null); // an empty repository
        // A commit 6 days before the setup now (inside the 7-day window).
        $setup = Carbon::now('UTC');
        file_put_contents($dir.'/file.txt', 'file');
        $this->commitAt($dir, 'six days', $this->iso($setup->copy()->subDays(6)));
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $this->assertSame(1, (int) $this->projectRow($this->lastProjectId)['git_commits_7d'], 'the commit is inside the 7-day window');
        $published = count($bridge->published);

        // Two days later the commit is 8 days old (outside the window): the
        // count changes (a coalescible difference), published once.
        Carbon::setTestNow($setup->copy()->addDays(2));
        $this->runScan();
        $this->assertSame(0, (int) $this->projectRow($this->lastProjectId)['git_commits_7d'], 'the commit has aged out of the 7-day window');
        $this->assertGreaterThan($published, count($bridge->published), 'the count change is published once');

        // A day later the count is unchanged: nothing published.
        Carbon::setTestNow($setup->copy()->addDays(3));
        $this->runScan();
        $this->assertSame(0, (int) $this->projectRow($this->lastProjectId)['git_commits_7d']);
        $this->assertSame($published + 1, count($bridge->published), 'later unchanged checks publish nothing');
    }

    public function test_publish_count_over_a_simulated_day_of_edits_every_15_minutes_is_at_most_24(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);
        $published = count($bridge->published);
        $this->assertGreaterThan(0, $published, 'the add and the first check publish');

        // A simulated day: 96 checks at 15-minute intervals, each an
        // uncommitted-only (coalescible) edit.
        $start = Carbon::now('UTC');
        for ($i = 1; $i <= 96; $i++) {
            Carbon::setTestNow($start->copy()->addMinutes(15 * $i));
            file_put_contents($dir.'/work.txt', 'edit-'.$i);
            $this->runScan();
        }

        $delta = count($bridge->published) - $published;
        $this->assertGreaterThanOrEqual(1, $delta, 'at least one coalescible publish happens over the day');
        $this->assertLessThanOrEqual(24, $delta, 'a project publishes at most one coalescible item per hour (24 a day)');
    }

    public function test_with_pulling_on_an_ahead_behind_change_from_the_users_own_fetch_is_held_and_published_after_the_hour(): void
    {
        $this->assertTrue((bool) config('project-portfolio.pull_enabled'), 'premise: pulling is on for the node (the default)');
        $repos = new PullRepoBuilder();
        try {
            $bridge = $this->enableRecordingBridge();
            $bare = $repos->bareRemote();
            $dir = $repos->clone($bare);
            $pusher = $repos->pusher($bare);
            $this->allowRoots($repos->root());
            $this->addAndCheck($dir);
            $this->assertSame(0, (int) $this->projectRow($this->lastProjectId)['git_behind'], 'premise: behind 0');

            // A coalescible change first, to open the hour.
            $t1 = Carbon::now('UTC')->addMinutes(20)->startOfSecond();
            Carbon::setTestNow($t1);
            file_put_contents($dir.'/work.txt', 'work');
            touch($dir.'/work.txt', $t1->getTimestamp());
            $this->runScan();
            $this->assertNotNull($this->locationRow($this->lastProjectId)['coalesced_publish_at'], 'the coalescible change opens the hour');
            $published = count($bridge->published);

            // The user's own fetch, 20 minutes later: only behind changes.
            $repos->pushCommits($pusher, 1);
            $fetch = $repos->plainGit($dir, ['fetch', '-q', 'origin']);
            $this->assertTrue($fetch->isSuccessful(), 'premise: the user fetched');
            Carbon::setTestNow($t1->copy()->addMinutes(20));
            $this->runScan();
            $this->assertSame($published, count($bridge->published), 'an ahead/behind-only change inside the hour is held (no item)');
            $this->assertSame(0, (int) $this->projectRow($this->lastProjectId)['git_behind'], 'the shared figure keeps its old value');

            // The first check at or after the hour publishes it.
            Carbon::setTestNow($t1->copy()->addMinutes(61));
            $this->runScan();
            $this->assertGreaterThan($published, count($bridge->published), 'the held change is published by the first check at or after the hour');
            $this->assertSame(1, (int) $this->projectRow($this->lastProjectId)['git_behind']);
        } finally {
            $repos->cleanup();
        }
    }

    // ------------------------------------------------------------------

    /** Stage everything and commit under an explicit committer/author date. */
    private function commitAt(string $dir, string $message, string $date): void
    {
        $env = [
            'GIT_AUTHOR_NAME'     => 'Fixture Author',
            'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
            'GIT_COMMITTER_NAME'  => 'Fixture Author',
            'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
            'GIT_AUTHOR_DATE'     => $date,
            'GIT_COMMITTER_DATE'  => $date,
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_SYSTEM'   => '/dev/null',
        ];
        foreach ([['git', 'add', '-A'], ['git', 'commit', '-m', $message]] as $args) {
            $process = new Process($args, $dir, $env);
            $process->setTimeout(120);
            $process->mustRun();
        }
    }

    /** An ISO-8601 UTC date string for a Carbon. */
    private function iso(Carbon $when): string
    {
        return $when->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
