<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-G1: the git facts a check stores, driven through the real scan path
 * (POST /projects plus the queued check). The check reads the local
 * repository only — the upstream ahead/behind comes from the local
 * remote-tracking ref, and no fetch or pull is ever run (proven with the
 * logging wrapper).
 */
class GitFactsTest extends TestCase
{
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

    public function test_the_branch_is_stored(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('git', $row['kind']);
        $this->assertSame('main', $row['git_branch']);
        $this->assertFalse((bool) $row['git_detached']);
        $this->assertCheckCompleted();
    }

    public function test_a_detached_head_stores_no_branch_and_flags_detached(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        file_put_contents($dir.'/second.txt', 'second');
        $commit = $this->fixtures->commit($dir, 'second');
        $this->fixtures->detach($dir, $commit);
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNull($row['git_branch'], 'a detached head stores no branch');
        $this->assertTrue((bool) $row['git_detached']);
        $this->assertCheckCompleted();
    }

    public function test_upstream_ahead_and_behind_come_from_the_local_bare_remote_without_a_fetch(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $bare = $this->fixtures->bareRemoteWithUpstream($dir);
        // The local is one commit ahead (a child of the pushed commit).
        file_put_contents($dir.'/ahead.txt', 'ahead');
        $this->fixtures->commit($dir, 'local-ahead');
        // The remote gains a different child (the local is one behind).
        $clone = $this->fixtures->root().'/upstream-clone';
        $this->git($this->fixtures->root(), ['clone', $bare, $clone]);
        file_put_contents($clone.'/behind.txt', 'behind');
        $this->fixtures->commit($clone, 'remote-ahead');
        $this->git($clone, ['push', 'origin', 'HEAD']);
        // The test (not Clarion) refreshes the local remote-tracking ref.
        $this->git($dir, ['fetch', 'origin']);
        $this->allowRoots($dir);
        $this->pointGitAtTheLoggingWrapper($dir);

        $this->addAndCheck($dir);

        $log = $this->logPathFor($dir);
        $content = is_file($log) ? (string) file_get_contents($log) : '';
        $this->assertStringNotContainsString('fetch', $content, 'the check must not fetch (the upstream facts come from the local remote-tracking ref)');
        $this->assertStringNotContainsString('pull', $content, 'the check must not pull');

        $row = $this->projectRow($this->lastProjectId);
        $this->assertTrue((bool) $row['git_has_upstream']);
        $this->assertSame(1, (int) $row['git_ahead']);
        $this->assertSame(1, (int) $row['git_behind']);
    }

    public function test_the_uncommitted_count_is_gits_entries_including_secret_pattern_files_counted_not_opened(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        // A tracked change plus untracked files, two of them secret patterns.
        file_put_contents($dir.'/README.md', "modified\n");
        file_put_contents($dir.'/new.txt', 'new');
        file_put_contents($dir.'/.env', 'SECRET='.bin2hex(random_bytes(8))."\n");
        file_put_contents($dir.'/id_rsa', 'PRIVATE-KEY\n');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(4, (int) $row['git_uncommitted'], 'the count is git\'s entries (the secret-pattern files are counted, not opened)');
    }

    public function test_the_last_commit_time_and_subject_are_stored(): void
    {
        $dir = $this->fixtures->gitRepo('repo'); // commits "initial" at the fixed date
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('2026-01-01 00:00:00', $row['git_last_commit_at'], 'the fixed fixture commit date');
        $this->assertSame('initial', $row['git_last_commit_subject']);
    }

    public function test_the_seven_and_thirty_day_commit_counts_use_the_commit_dates(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null); // an empty repository
        // Two commits inside 7 days, three inside 30 days (outside 7), made
        // oldest first (a chronological history; the backdated order is the
        // sibling test's).
        foreach ([20, 15, 10, 5, 3] as $days) {
            file_put_contents($dir."/file{$days}.txt", (string) $days);
            $this->commitAt($dir, "commit {$days}d", $this->daysAgo($days));
        }
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(2, (int) $row['git_commits_7d'], 'two commits inside 7 days');
        $this->assertSame(5, (int) $row['git_commits_30d'], 'five commits inside 30 days');
    }

    public function test_the_seven_and_thirty_day_commit_counts_count_a_backdated_history(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null); // an empty repository
        // The same five commits, made newest-date-first (the HEAD is the
        // oldest, 20 days ago): the committer dates are not monotonic along
        // the history (a backdated chain, as rebases and imported history
        // make), and the count must still see the two recent commits.
        foreach ([3, 5, 10, 15, 20] as $days) {
            file_put_contents($dir."/file{$days}.txt", (string) $days);
            $this->commitAt($dir, "commit {$days}d", $this->daysAgo($days));
        }
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(2, (int) $row['git_commits_7d'], 'two commits inside 7 days');
        $this->assertSame(5, (int) $row['git_commits_30d'], 'five commits inside 30 days');
    }

    public function test_an_empty_repository_has_no_commit_facts_and_last_change_at_is_first_seen_at(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null); // git init -b main, no commits
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNull($row['git_last_commit_at'], 'no last commit for an empty repository');
        $this->assertNull($row['git_last_commit_subject']);
        $this->assertSame('main', $row['git_branch'], 'an unborn branch keeps its name (DM: null only when detached or plain)');
        $this->assertFalse((bool) $row['git_detached']);
        $this->assertSame($row['first_seen_at'], $row['last_change_at'], 'last_change_at is first_seen_at for an empty repository');

        $state = $this->show()['activity_state'];
        $this->assertSame('active', $state, 'an empty repository checked now is active');
    }

    public function test_the_first_check_last_change_at_is_the_newest_uncommitted_mtime_and_is_dormant_and_at_risk(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null);
        // A commit 90 days ago, then an uncommitted edit 60 days ago.
        file_put_contents($dir.'/work.txt', 'v1');
        $this->commitAt($dir, 'old commit', $this->daysAgo(90));
        file_put_contents($dir.'/work.txt', 'v2');
        $mtime = $this->mtimeDaysAgo(60);
        $this->touchDate($dir.'/work.txt', $mtime);
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $expected = $this->utc($mtime);
        $this->assertSame($expected, $row['last_change_at'], 'last_change_at is the newest uncommitted mtime (newer than the last commit)');
        $this->assertSame($expected, $row['git_uncommitted_since']);

        $body = $this->show();
        $this->assertSame('dormant', $body['activity_state'], '60 days old is dormant');
        $this->assertTrue($body['at_risk'], 'stale uncommitted work is at risk');
    }

    public function test_deletions_only_move_last_change_at_to_the_last_commit_time(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null);
        $commitTs = $this->mtimeDaysAgo(20);
        file_put_contents($dir.'/gone.txt', 'x');
        $this->commitAt($dir, 'commit', $this->iso($commitTs));
        // A deletion only: the uncommitted entry is not a regular file.
        unlink($dir.'/gone.txt');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame($this->utc($commitTs), $row['last_change_at'], 'with deletions only, last_change_at is the last commit time');

        $this->assertSame('quiet', $this->show()['activity_state'], '20 days old is quiet');
    }

    public function test_a_future_mtime_is_capped_at_now(): void
    {
        $dir = $this->fixtures->gitRepo('repo', null);
        file_put_contents($dir.'/work.txt', 'v1');
        $this->commitAt($dir, 'commit', $this->daysAgo(1));
        file_put_contents($dir.'/work.txt', 'v2');
        $this->touchDate($dir.'/work.txt', strtotime('2030-01-01 00:00:00'));
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNotNull($row['last_change_at']);
        $this->assertLessThan('2030-01-01 00:00:00', $row['last_change_at'], 'a future mtime is capped at now, not stored as 2030');
        $this->assertGreaterThanOrEqual($this->utc(time() - 60), $row['last_change_at'], 'the capped value is at or after now');
        $this->assertSame('active', $this->show()['activity_state']);
    }

    public function test_a_nested_repository_is_checked_independently_of_its_parent(): void
    {
        $alpha = $this->fixtures->gitRepo('alpha', 'README.md', 'alpha');
        $beta = $alpha.'/packages/beta';
        mkdir($beta, 0700, true);
        $this->git($beta, ['init', '-b', 'beta-branch']);
        file_put_contents($beta.'/b.txt', 'beta');
        $this->fixtures->commit($beta, 'beta');
        $this->allowRoots($this->fixtures->root());

        $this->addAndCheck($alpha);
        $alphaRow = $this->projectRow($this->lastProjectId);
        $this->assertSame('main', $alphaRow['git_branch'], 'the parent keeps its own branch');
        $this->assertSame(1, (int) $alphaRow['file_count'], 'the nested repository is a single skipped entry (not descended into)');

        $this->addAndCheck($beta);
        $betaRow = $this->projectRow($this->lastProjectId);
        $this->assertSame('beta-branch', $betaRow['git_branch'], 'the nested repository is checked independently');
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

    /** Run git in $cwd with an isolated config (the test's own git, not Clarion's). */
    private function git(string $cwd, array $args): string
    {
        $process = new Process(
            array_merge(['git'], $args),
            $cwd,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(120);
        $process->mustRun();

        return trim($process->getOutput());
    }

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

    /** An ISO-8601 UTC date $days before now (noon, so the boundary is clear). */
    private function daysAgo(int $days): string
    {
        return Carbon::now('UTC')->subDays($days)->setTime(12, 0, 0)->format('Y-m-d\TH:i:s\Z');
    }

    /** A unix timestamp $days before now (noon UTC). */
    private function mtimeDaysAgo(int $days): int
    {
        return Carbon::now('UTC')->subDays($days)->setTime(12, 0, 0)->getTimestamp();
    }

    /** An ISO-8601 UTC date string for a unix timestamp. */
    private function iso(int $ts): string
    {
        return Carbon::createFromTimestamp($ts, 'UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /** Set a file's mtime to a unix timestamp. */
    private function touchDate(string $path, int $ts): void
    {
        $process = new Process(['touch', '-d', '@'.$ts, $path]);
        $process->setTimeout(30);
        $process->mustRun();
    }

    /** Format a unix timestamp as the app stores it (UTC). */
    private function utc(int $ts): string
    {
        return Carbon::createFromTimestamp($ts, 'UTC')->format('Y-m-d H:i:s');
    }
}
