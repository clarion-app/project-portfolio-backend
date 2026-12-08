<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-G2: the change rule on later checks, driven through `runScan()` with
 * `Carbon::setTestNow` advanced past the interval (and, for the
 * coalescible cases, past the 60-minute coalescing window, so
 * coalescing does not hold a change the test is asserting on). A new
 * commit, a branch switch, new uncommitted work and a re-edit of an
 * already modified file each move `last_change_at`; nothing else does;
 * `last_change_at` never moves backwards; `git_uncommitted_since` is
 * kept while the uncommitted part is unchanged and null when clean;
 * at-risk end to end; and a changed scan interval applies from the next
 * check.
 */
class GitChangeTest extends TestCase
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

    public function test_a_new_commit_changes_last_change_at(): void
    {
        $dir = $this->fixtures->gitRepo('repo'); // "initial" at 2026-01-01
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $before = $this->projectRow($this->lastProjectId)['last_change_at'];
        $this->assertSame('2026-01-01 00:00:00', $before, 'the first check is the fixed fixture commit date');

        $now = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($now);
        // A new commit on the same branch, dated at the advanced now.
        file_put_contents($dir.'/next.txt', 'next');
        $this->commitAt($dir, 'next', $this->iso($now));

        $this->runScan();

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNotSame($before, $row['last_change_at'], 'a new commit moves last_change_at');
        $this->assertSame($this->utc($now), $row['last_change_at'], 'last_change_at is the new commit time');
        $this->assertSame('next', $row['git_last_commit_subject']);
    }

    public function test_a_branch_switch_changes_last_change_at(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->branch($dir, 'other'); // at the same (old) commit
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $before = $this->projectRow($this->lastProjectId)['last_change_at'];
        $this->assertSame('2026-01-01 00:00:00', $before, 'the first check is the fixed fixture commit date');

        $now = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($now);
        $this->fixtures->checkout($dir, 'other');

        $this->runScan();

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('other', $row['git_branch']);
        $this->assertNotSame($before, $row['last_change_at'], 'a branch switch moves last_change_at');
        $this->assertSame($this->utc($now), $row['last_change_at'], 'switching to an older branch moves it to now');
    }

    public function test_new_uncommitted_work_changes_last_change_at(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $before = $this->projectRow($this->lastProjectId)['last_change_at'];
        $this->assertSame('2026-01-01 00:00:00', $before, 'the first check is the fixed fixture commit date');

        $now = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($now);
        file_put_contents($dir.'/work.txt', 'work'); // new uncommitted work

        $this->runScan();

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(1, (int) $row['git_uncommitted']);
        $this->assertNotSame($before, $row['last_change_at'], 'new uncommitted work moves last_change_at');
        $this->assertSame($this->utc($now), $row['last_change_at']);
    }

    public function test_re_editing_an_already_modified_file_changes_last_change_at(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        // First uncommitted edit (a coalescible change, saved; the first
        // check left coalesced_publish_at null, so it is not held).
        $t1 = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/work.txt', 'v1');
        $this->runScan();
        $afterFirst = $this->projectRow($this->lastProjectId)['last_change_at'];
        $this->assertSame($this->utc($t1), $afterFirst, 'the first uncommitted edit moves last_change_at');

        // Re-edit the same (already modified) file: the status line is the
        // same, but the size/mtime change the uncommitted part. More than
        // an hour after the previous coalescible save, so it is not held.
        $t2 = $t1->copy()->addMinutes(61);
        Carbon::setTestNow($t2);
        file_put_contents($dir.'/work.txt', 'v1-extended');
        $this->touchDate($dir.'/work.txt', $t2->getTimestamp());
        $this->runScan();

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNotSame($afterFirst, $row['last_change_at'], 're-editing an already modified file moves last_change_at');
        $this->assertSame($this->utc($t2), $row['last_change_at']);
    }

    public function test_a_check_with_no_change_updates_last_checked_at_only_and_publishes_nothing(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->add($dir);
        $this->workQueueOnce(); // the first check
        $firstCheckedAt = $this->locationRow($this->lastProjectId)['last_checked_at'];
        $published = count($bridge->published);
        $this->assertGreaterThan(0, $published, 'the add and the first check publish');

        $now = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($now);
        $this->runScan(); // no change on disk

        $row = $this->projectRow($this->lastProjectId);
        $loc = $this->locationRow($this->lastProjectId);
        $this->assertNotSame($firstCheckedAt, $loc['last_checked_at'], 'a check with no change still updates last_checked_at');
        $this->assertSame($row['last_change_at'], '2026-01-01 00:00:00', 'last_change_at is untouched by a check with no change');
        $this->assertSame($published, count($bridge->published), 'a check with no change publishes nothing');
    }

    public function test_a_branch_name_over_255_characters_is_not_a_change_on_every_check(): void
    {
        // A valid branch name may exceed the stored 255-character cut (only
        // each component is limited); the comparison must use the cut value.
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo');
        $long = 'feature/'.str_repeat('a', 200).'/'.str_repeat('b', 100);
        $this->fixtures->branch($dir, $long);
        $this->fixtures->checkout($dir, $long);
        $this->allowRoots($dir);
        $this->add($dir);
        $this->workQueueOnce(); // the first check
        $before = $this->projectRow($this->lastProjectId)['last_change_at'];
        $published = count($bridge->published);

        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->runScan(); // no change on disk

        $this->assertSame($before, $this->projectRow($this->lastProjectId)['last_change_at'], 'an unchanged long branch is not a change');
        $this->assertSame($published, count($bridge->published), 'and publishes nothing');
    }

    public function test_last_change_at_never_moves_backwards_switching_to_an_older_branch(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null); // an empty repository
        // A recent commit on main (the baseline last_change_at).
        $recent = Carbon::now('UTC');
        file_put_contents($dir.'/recent.txt', 'recent');
        $this->commitAt($dir, 'recent', $this->iso($recent));
        // An older branch whose last commit is a year ago.
        $this->fixtures->branch($dir, 'old'); // create 'old' at the 'recent' commit
        $this->fixtures->checkout($dir, 'old'); // check out 'old'
        $yearAgo = Carbon::now('UTC')->subYears(1);
        file_put_contents($dir.'/old.txt', 'old');
        $this->commitAt($dir, 'old', $this->iso($yearAgo)); // commit on 'old'
        $this->fixtures->checkout($dir, 'main'); // back to main (the 'recent' commit)
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $before = $this->projectRow($this->lastProjectId)['last_change_at'];
        $this->assertSame($this->utc($recent), $before, 'the baseline is the recent commit time');

        $now = $recent->copy()->addMinutes(61);
        Carbon::setTestNow($now);
        $this->fixtures->checkout($dir, 'old'); // switch to the year-old branch

        $this->runScan();

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('old', $row['git_branch']);
        $this->assertNotSame($this->utc($yearAgo), $row['last_change_at'], 'last_change_at never moves backwards to the older branch commit time');
        $this->assertSame($this->utc($now), $row['last_change_at'], 'switching to an older branch moves it to now');
    }

    public function test_last_change_at_never_moves_backwards_fast_forward_to_old_dated_commits(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null); // an empty repository
        // A recent commit (the baseline), then a fast-forward on the same
        // branch to a commit dated a year ago.
        $recent = Carbon::now('UTC');
        file_put_contents($dir.'/recent.txt', 'recent');
        $this->commitAt($dir, 'recent', $this->iso($recent));
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $before = $this->projectRow($this->lastProjectId)['last_change_at'];
        $this->assertSame($this->utc($recent), $before, 'the baseline is the recent commit time');

        $now = $recent->copy()->addMinutes(61);
        Carbon::setTestNow($now);
        $yearAgo = $recent->copy()->subYears(1);
        file_put_contents($dir.'/old.txt', 'old');
        $this->commitAt($dir, 'old-dated', $this->iso($yearAgo)); // fast-forward, same branch

        $this->runScan();

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('main', $row['git_branch']);
        $this->assertSame($before, $row['last_change_at'], 'a fast-forward to old-dated commits leaves last_change_at where it was (the commit time is older than the previous value)');
    }

    public function test_git_uncommitted_since_is_kept_while_unchanged_and_null_when_clean(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $since = Carbon::now('UTC')->subDay(); // the uncommitted work is a day old
        file_put_contents($dir.'/work.txt', 'work');
        $this->touchDate($dir.'/work.txt', $since->getTimestamp());
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $first = $this->projectRow($this->lastProjectId)['git_uncommitted_since'];
        $this->assertSame($this->utc($since), $first, 'the first check sets git_uncommitted_since to the uncommitted mtime');

        // The uncommitted part is unchanged: git_uncommitted_since is kept.
        $now = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($now);
        $this->runScan();
        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame($first, $row['git_uncommitted_since'], 'git_uncommitted_since is kept while the uncommitted part is unchanged');

        // The work tree is cleaned: git_uncommitted_since is null.
        $later = $now->copy()->addMinutes(61);
        Carbon::setTestNow($later);
        unlink($dir.'/work.txt');
        $this->runScan();
        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(0, (int) $row['git_uncommitted']);
        $this->assertNull($row['git_uncommitted_since'], 'git_uncommitted_since is null when the work tree is clean');
    }

    public function test_at_risk_end_to_end(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $since = Carbon::now('UTC'); // the uncommitted work is made now
        file_put_contents($dir.'/work.txt', 'work');
        $this->touchDate($dir.'/work.txt', $since->getTimestamp());
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        // +6 days: not yet at risk (the work is 6 days old, the threshold is 7).
        Carbon::setTestNow($since->copy()->addDays(6));
        $this->runScan();
        $this->assertFalse($this->show()['at_risk'], 'uncommitted work left 6 days is not at risk');

        // +8 days: at risk (the work is 8 days old). The uncommitted part is
        // unchanged, so git_uncommitted_since is kept at the original mtime.
        Carbon::setTestNow($since->copy()->addDays(8));
        $this->runScan();
        $this->assertTrue($this->show()['at_risk'], 'uncommitted work left 8 days is at risk');
    }

    public function test_a_changed_scan_interval_applies_from_each_projects_next_check(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        // Change the interval; it applies from the project's next check.
        config(['project-portfolio.scan_interval_minutes' => 30]);
        $now = Carbon::now('UTC')->addMinutes(61);
        Carbon::setTestNow($now);
        $this->runScan();

        $loc = $this->locationRow($this->lastProjectId);
        $next = strtotime((string) $loc['next_check_at']);
        $this->assertGreaterThan(strtotime((string) $now) + 29 * 60, $next, 'the next check is now + the changed 30-minute interval');
        $this->assertLessThan(strtotime((string) $now) + 31 * 60, $next, 'the next check is now + the changed 30-minute interval');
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

    /** Set a file's mtime to a unix timestamp. */
    private function touchDate(string $path, int $ts): void
    {
        $process = new Process(['touch', '-d', '@'.$ts, $path]);
        $process->setTimeout(30);
        $process->mustRun();
    }

    /** Format a Carbon as the app stores it (UTC). */
    private function utc(Carbon $when): string
    {
        return $when->copy()->setTimezone('UTC')->format('Y-m-d H:i:s');
    }
}
