<?php

namespace Tests\Feature\Safety;

use ClarionApp\ProjectPortfolio\Git\GitRunner;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\DirectorySnapshot;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-S2 (runner level): a check never writes anything in the project, `.git`
 * included — with a dirty work tree whose index is stale, the
 * `DirectorySnapshot` (path, type, size, mtime, ctime, SHA-256, `.git`
 * included) is identical after every allowlisted call (no `index`,
 * `index.lock`, untracked cache or `FETCH_HEAD` change). The
 * plain-directory listing's temporary bare repository is created and removed
 * in the system temp dir, never in the project. Extended in T053: the add
 * plus the queued check.
 */
class NoWriteTest extends TestCase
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
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_no_allowlisted_call_writes_anything_in_a_dirty_repository_with_a_stale_index(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        // A dirty work tree whose index is stale: the file changed after the
        // index was written, so an un-hardened `git status` would refresh
        // (rewrite) the index.
        file_put_contents($dir.'/README.md', "modified\n");
        // Let the clock advance past the second in which the index was last
        // written (at the commit), so a refreshed index shows up as an mtime
        // change in the snapshot (which records integer-second mtimes).
        usleep(1100000);
        $this->allow($dir);
        config(['project-portfolio.git_binary' => 'git']);

        $before = new DirectorySnapshot($dir);
        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        $runner->status($dir, $repo);
        $runner->lastCommit($dir, $repo);
        $runner->commitCount($dir, $repo, 1750000000);
        $runner->lsFiles($dir, $repo, ['**/vendor/**']);

        $after = new DirectorySnapshot($dir);
        $this->assertSame([], $before->diff($after), 'no allowlisted call may write anything in the project, .git included');
    }

    public function test_the_plain_directory_listing_temporary_bare_repository_is_never_in_the_project(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/a.txt', 'a');
        $this->allow($dir);
        config(['project-portfolio.git_binary' => 'git']);

        $before = new DirectorySnapshot($dir);
        $tempDirsBefore = $this->tempBareRepos();

        $runner = new GitRunner();
        $runner->lsFilesPlain($dir, ['**/vendor/**']);

        $after = new DirectorySnapshot($dir);
        $this->assertSame([], $before->diff($after), 'the plain listing must not write anything in the project (no bare repository in the project)');
        $this->assertSame($tempDirsBefore, $this->tempBareRepos(), 'the temporary bare repository is created and removed in the system temp dir (no leftover)');
    }

    // ------------------------------------------------------------------
    // T053: the add plus the queued check, the real scan path.

    public function test_the_add_and_the_queued_check_write_nothing_in_a_dirty_repository_with_a_stale_index(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        // A dirty work tree whose index is stale: the file changed after the
        // index was written, so an un-hardened `git status` would refresh
        // (rewrite) the index.
        file_put_contents($dir.'/README.md', "modified\n");
        usleep(1100000);
        $this->allowRoots($dir);

        $before = new DirectorySnapshot($dir);
        $this->addAndCheck($dir);

        $this->assertCheckCompleted();
        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), 'the add and the queued check must not write anything in the project, .git included');
    }

    public function test_the_add_and_the_queued_check_write_nothing_in_a_plain_directory_and_leave_no_temp_bare_repository(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/a.txt', 'a');
        $this->allowRoots($dir);

        $before = new DirectorySnapshot($dir);
        $tempDirsBefore = $this->tempBareRepos();

        $this->addAndCheck($dir);

        $this->assertCheckCompleted();
        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), 'the add and the queued check must not write anything in the project');
        $this->assertSame($tempDirsBefore, $this->tempBareRepos(), 'the temporary bare repository is created and removed in the system temp dir (no leftover)');
    }

    // ------------------------------------------------------------------
    // T082: check now and remove leave the snapshot identical.

    public function test_check_now_leaves_the_snapshot_identical(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        // A dirty work tree whose index is stale.
        file_put_contents($dir.'/README.md', "modified\n");
        usleep(1100000);
        $this->allowRoots($dir);

        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check

        $before = new DirectorySnapshot($dir);
        $check = $this->actingAs($user)->post($this->api('/projects/'.$id.'/check'));
        $check->assertStatus(202, $check->getContent()); // check now is accepted
        $this->workQueueOnce(); // the check now's job runs the check

        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), 'check now must not write anything in the project, .git included');
    }

    public function test_remove_leaves_the_snapshot_identical(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        file_put_contents($dir.'/README.md', "modified\n");
        usleep(1100000);
        $this->allowRoots($dir);

        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check

        $before = new DirectorySnapshot($dir);
        $remove = $this->actingAs($user)->delete($this->api('/projects/'.$id));
        $remove->assertStatus(204, $remove->getContent()); // remove is accepted

        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), 'remove must not write anything in the project, .git included');
    }

    // ------------------------------------------------------------------
    // T093: a move away, the old node's clean-up sweep and a move here leave
    // both directories' snapshots identical (the move is read-only on disk).
    // Red until the move lands (T096); the move is a 501 stub for now.

    public function test_a_move_away_and_the_old_nodes_clean_up_sweep_leave_both_directories_unchanged(): void
    {
        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $dirB = $this->fixtures->plainDir('code-b');
        file_put_contents($dirB.'/b.txt', 'b');
        $this->allowRoots($dirA, $dirB);

        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // the add's check

        $beforeA = new DirectorySnapshot($dirA);
        $beforeB = new DirectorySnapshot($dirB);

        // Move it to a different directory (a move away / repoint).
        $move = $this->actingAs($user)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB]);
        $move->assertStatus(202, $move->getContent()); // the move is accepted
        $this->workQueueOnce(); // the new directory's first check
        $this->runScan(); // the old node's clean-up sweep

        $this->assertSame([], $beforeA->diff(new DirectorySnapshot($dirA)), 'the move away and the old node\'s clean-up sweep touch no file on the old directory');
        $this->assertSame([], $beforeB->diff(new DirectorySnapshot($dirB)), 'the move away touches no file on the new directory');
    }

    // ------------------------------------------------------------------

    private function allow(string ...$dirs): void
    {
        config(['project-portfolio.allowed_roots' => implode(':', $dirs)]);
    }

    /** The pp-git-* bare repositories currently in the system temp dir. */
    private function tempBareRepos(): array
    {
        $repos = [];
        foreach (glob(sys_get_temp_dir().'/pp-git-*') ?: [] as $path) {
            $repos[] = $path;
        }
        sort($repos);

        return $repos;
    }
}
