<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\DirectorySnapshot;
use Tests\Support\ProjectFixtures;

/**
 * The fixture and snapshot helpers work against the real git binary: commits
 * are deterministic, the snapshot detects a one-byte change, a touched mtime,
 * and a new file under .git, the logging wrapper runs the real git, and
 * cleanup removes a mode-000 tree.
 */
class ProjectFixturesTest extends TestCase
{
    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
    }

    public function test_git_repo_commits_are_deterministic(): void
    {
        $a = $this->fixtures->gitRepo('repo-a', 'README.md', "hello\n");
        $b = $this->fixtures->gitRepo('repo-b', 'README.md', "hello\n");

        $shaA = $this->git($a, ['rev-parse', 'HEAD']);
        $shaB = $this->git($b, ['rev-parse', 'HEAD']);

        $this->assertSame($shaA, $shaB, 'identical content, identity and date must yield the same commit id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $shaA);
    }

    public function test_commit_branch_and_detach(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->assertSame('main', $this->fixtures->currentBranch($dir));

        file_put_contents($dir.'/second.txt', 'second');
        $this->fixtures->commit($dir, 'second');
        $this->fixtures->branch($dir, 'feature');

        $this->git($dir, ['checkout', 'main']);
        $mainSha = $this->git($dir, ['rev-parse', 'main']);
        $this->fixtures->detach($dir, $mainSha);

        $this->assertSame('HEAD', $this->fixtures->currentBranch($dir), 'detached HEAD reports HEAD');
    }

    public function test_bare_remote_with_upstream(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $bare = $this->fixtures->bareRemoteWithUpstream($dir);

        $this->assertTrue(is_dir($bare.'/.git') || file_exists($bare.'/config'), 'a bare repo has a config');
        $branches = $this->git($dir, ['branch', '-rv']);
        $this->assertStringContainsString('origin/main', $branches, 'the push sets upstream tracking');
    }

    public function test_snapshot_detects_a_one_byte_change(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        $before = new DirectorySnapshot($dir);

        file_put_contents($dir.'/README.md', "hellO\n"); // one byte changed
        $after = new DirectorySnapshot($dir);

        $this->assertFalse($before->equals($after));
        $diff = implode("\n", $after->diff($before));
        $this->assertStringContainsString('README.md', $diff);
        $this->assertStringContainsString('sha256', $diff, 'a content change shows up as a hash change');
    }

    public function test_snapshot_detects_a_touched_mtime(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        $before = new DirectorySnapshot($dir);

        (new Process(['touch', '-d', '2020-01-01 00:00:00', $dir.'/README.md']))->mustRun();
        $after = new DirectorySnapshot($dir);

        $this->assertFalse($before->equals($after));
        $this->assertStringContainsString('mtime', implode("\n", $after->diff($before)));
    }

    public function test_snapshot_detects_a_new_file_under_dot_git(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $before = new DirectorySnapshot($dir);

        file_put_contents($dir.'/.git/NEW-MARKER', 'x');
        $after = new DirectorySnapshot($dir);

        $this->assertTrue($after->has('.git/NEW-MARKER'), 'the walk includes .git');
        $this->assertStringContainsString('added: .git/NEW-MARKER', implode("\n", $after->diff($before)));
    }

    public function test_the_logging_wrapper_runs_the_real_git_and_logs_the_args(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $log = $this->fixtures->root().'/git-logging.log';

        $process = new Process([$this->fixtures->bin('git-logging'), 'rev-parse', 'HEAD'], $dir, ['PP_GIT_LOG' => $log]);
        $process->mustRun();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', trim($process->getOutput()), 'the wrapper execs the real git');
        $this->assertStringContainsString('args: rev-parse HEAD', (string) file_get_contents($log));
    }

    public function test_cleanup_removes_a_mode_000_tree(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->chmod000($dir);

        $this->assertFalse(is_readable($dir.'/README.md'), 'the tree is mode 000');

        $this->fixtures->cleanup();
        $this->assertFalse(is_dir($this->fixtures->root()), 'cleanup removes the whole run root');
    }

    public function test_hostile_configs_point_at_the_wrappers(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->hostileFsmonitor($dir);
        $this->fixtures->hostilePager($dir);

        $this->assertStringContainsString(
            'git-sleep',
            $this->git($dir, ['config', '--get', 'core.fsmonitor'])
        );
        $this->assertStringContainsString(
            'git-sleep',
            $this->git($dir, ['config', '--get', 'core.pager'])
        );
    }

    private function git(string $cwd, array $args): string
    {
        $process = new Process(array_merge(['git'], $args), $cwd);
        $process->setTimeout(60);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
