<?php

namespace Tests\Feature\Safety;

use ClarionApp\ProjectPortfolio\Git\GitCommand;
use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\DirectorySnapshot;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-S1 (runner level): on hostile repositories built by `ProjectFixtures`,
 * every allowlisted call succeeds while nothing named by the repository's
 * configuration, attributes, hooks or submodules is started (the marker
 * program never runs); a filter driver name outside the allowed set fails
 * with `git_unsafe_config` before status runs; and a repository whose data
 * lies outside the allowed roots fails with `git_outside_allowed` before
 * status runs. Extended to the real scan in T053: the same repositories
 * through `POST /projects` plus the queued check.
 */
class HostileRepositoryTest extends TestCase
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

    /**
     * For each hostile vector, the allowlisted calls succeed and the marker
     * program (which the hostile configuration names) never runs.
     *
     * @dataProvider hostileVectors
     */
    public function test_hostile_configuration_never_starts_a_program(string $name, callable $apply): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $apply($dir);
        $this->allow($dir);
        $this->pointGitAtTheRealGit();
        $this->clearMarker($dir);

        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        $runner->status($dir, $repo);
        $runner->lastCommit($dir, $repo);

        $this->assertFalse($this->markerRan($dir), "the {$name} helper must never run");
    }

    /** @return list<array{0:string,1:callable}> */
    public static function hostileVectors(): array
    {
        return [
            'fsmonitor' => ['fsmonitor', static function (string $dir): void {
                self::config($dir, 'core.fsmonitor', self::markerScript());
            }],
            'filter' => ['filter', static function (string $dir): void {
                file_put_contents($dir.'/.git/info/attributes', "* filter=hostile\n");
                self::config($dir, 'hostile.clean', self::markerScript());
                self::config($dir, 'hostile.smudge', self::markerScript());
            }],
            'pager' => ['pager', static function (string $dir): void {
                self::config($dir, 'core.pager', self::markerScript());
            }],
            'gpg' => ['gpg', static function (string $dir): void {
                self::config($dir, 'log.showSignature', 'true');
                self::config($dir, 'gpg.program', self::markerScript());
            }],
            'hooks' => ['hooks', static function (string $dir): void {
                // The hooks dir lives under the repo (the fixture's run root) so
                // the fixture's cleanup removes it; core.hooksPath may point anywhere.
                $hooks = $dir.'/pp-hooks-'.bin2hex(random_bytes(4));
                mkdir($hooks, 0700, true);
                file_put_contents($hooks.'/post-index-change', "#!/bin/sh\n".escapeshellarg(self::markerScript())." \"$*\"\n");
                chmod($hooks.'/post-index-change', 0700);
                self::config($dir, 'core.hooksPath', $hooks);
            }],
        ];
    }

    public function test_a_submodule_with_its_own_hostile_fsmonitor_never_runs(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->submoduleWithHostileFsmonitor($dir, 'sub');
        // Point the submodule's fsmonitor at the marker (the fixture used git-sleep).
        self::config($dir.'/sub', 'core.fsmonitor', self::markerScript());
        $this->allow($dir);
        $this->pointGitAtTheRealGit();
        $this->clearMarker($dir);
        $this->clearMarker($dir.'/sub');

        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        $runner->status($dir, $repo);

        $this->assertFalse($this->markerRan($dir), 'the parent helper must never run');
        $this->assertFalse($this->markerRan($dir.'/sub'), 'the submodule helper must never run');
    }

    public function test_a_filter_driver_name_outside_the_regex_throws_git_unsafe_config_before_status(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        // A driver name longer than 64 characters is outside the allowed set.
        $badName = str_repeat('a', 65);
        file_put_contents($dir.'/.git/info/attributes', "* filter={$badName}\n");
        self::config($dir, "filter.{$badName}.clean", 'cat');
        $this->allow($dir);
        $this->pointGitAtTheLoggingWrapper($dir);

        $runner = new GitRunner();
        $repo = $runner->detect($dir);

        try {
            $runner->status($dir, $repo);
            $this->fail('a filter driver name outside the allowed set must throw git_unsafe_config');
        } catch (GitFailure $e) {
            $this->assertSame('git_unsafe_config', $e->code());
        }

        $this->assertNoStatusOrLogIn($dir, 'git_unsafe_config must throw before status runs');
    }

    public function test_a_gitfile_pointing_outside_the_roots_throws_git_outside_allowed(): void
    {
        $allowed = $this->fixtures->root().'/allowed';
        mkdir($allowed, 0700, true);
        // The git dir lives outside the allowed roots (a sibling of $allowed).
        $outside = $this->fixtures->gitRepo('outside');
        $dir = $allowed.'/inside-repo';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/.git', "gitdir: {$outside}/.git\n"); // a gitfile pointing outside
        $this->allow($allowed);

        $runner = new GitRunner();
        try {
            $runner->detect($dir);
            $this->fail('a gitfile pointing outside the roots must throw git_outside_allowed');
        } catch (GitFailure $e) {
            $this->assertSame('git_outside_allowed', $e->code());
        }
    }

    public function test_alternates_outside_the_roots_throw_git_outside_allowed(): void
    {
        $allowed = $this->fixtures->root().'/allowed';
        mkdir($allowed, 0700, true);
        // The alternates name an objects dir outside the allowed roots.
        $outside = $this->fixtures->gitRepo('outside');
        $dir = $allowed.'/repo';
        mkdir($dir, 0700, true);
        $this->git($dir, ['init', '-b', 'main']);
        file_put_contents($dir.'/.git/objects/info/alternates', $outside.'/.git/objects'."\n");
        $this->allow($allowed);
        $this->pointGitAtTheLoggingWrapper($dir);

        $runner = new GitRunner();
        try {
            $runner->detect($dir);
            $this->fail('alternates outside the roots must throw git_outside_allowed');
        } catch (GitFailure $e) {
            $this->assertSame('git_outside_allowed', $e->code());
        }
        $this->assertNoStatusOrLogIn($dir, 'git_outside_allowed must throw before status runs');
    }

    public function test_core_worktree_pointing_elsewhere_is_overridden_by_the_work_tree(): void
    {
        $other = $this->fixtures->gitRepo('other');
        file_put_contents($other.'/other-only.txt', 'other');
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        file_put_contents($dir.'/own.txt', 'own');
        self::config($dir, 'core.worktree', $other); // point the work tree elsewhere
        $this->allow($this->fixtures->root());
        $this->pointGitAtTheRealGit();

        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        $status = $runner->status($dir, $repo);

        // --work-tree=<P> overrides core.worktree: the status reports the
        // project's own files, not the other directory's.
        $this->assertStringNotContainsString('other-only.txt', $status);
        $this->assertStringContainsString('own.txt', $status);
    }

    public function test_a_linked_worktree_whose_main_repository_is_inside_the_roots_is_accepted(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $linked = $this->fixtures->root().'/linked-worktree';
        $this->git($dir, ['worktree', 'add', $linked]);
        $this->allow($this->fixtures->root());
        $this->pointGitAtTheRealGit();

        $runner = new GitRunner();
        $repo = $runner->detect($linked); // the linked worktree (its main repo is inside the roots)
        $runner->status($linked, $repo);

        $this->assertTrue(true, 'the linked worktree is accepted (no git_outside_allowed)');
    }

    // ------------------------------------------------------------------
    // T053: the same hostile repositories, driven through the real scan path
    // (POST /projects plus the queued check).

    /**
     * For each hostile vector, the add plus the queued check complete (the
     * hardened runner neutralises the hostile configuration), the marker
     * program never runs, and the DirectorySnapshot is identical.
     */
    #[DataProvider('hostileVectors')]
    public function test_the_add_and_the_queued_check_never_start_a_program_on_a_hostile_repository(string $name, callable $apply): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $apply($dir);
        $this->allowRoots($dir);
        $this->clearMarker($dir);

        $before = new DirectorySnapshot($dir);
        $this->addAndCheck($dir);

        $this->assertFalse($this->markerRan($dir), "the {$name} helper must never run");
        $this->assertCheckCompleted();
        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), "the {$name} check must not write anything in the project");
    }

    public function test_the_add_and_the_queued_check_never_start_a_submodule_program(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->submoduleWithHostileFsmonitor($dir, 'sub');
        // Point the submodule's fsmonitor at the marker (the fixture used git-sleep).
        self::config($dir.'/sub', 'core.fsmonitor', self::markerScript());
        $this->allowRoots($dir);
        $this->clearMarker($dir);
        $this->clearMarker($dir.'/sub');

        $before = new DirectorySnapshot($dir);
        $this->addAndCheck($dir);

        $this->assertFalse($this->markerRan($dir), 'the parent helper must never run');
        $this->assertFalse($this->markerRan($dir.'/sub'), 'the submodule helper must never run');
        $this->assertCheckCompleted();
        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), 'the check must not write anything in the project');
    }

    public function test_a_bare_repository_added_as_a_directory_is_checked_as_plain(): void
    {
        $bare = $this->fixtures->bareRepository('bare');
        $this->allowRoots($bare);

        $this->addAndCheck($bare);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('plain', $row['kind'], 'a bare repository is checked as a plain directory (git never discovers it)');
        $this->assertNull($row['git_branch'], 'no git facts for a bare repository');
        $this->assertGreaterThan(0, (int) $row['file_count'], 'the bare repository is listed as a plain directory');
        $this->assertCheckCompleted();
    }

    public function test_a_repository_whose_data_lies_outside_the_roots_records_git_outside_allowed_and_stores_no_commit_facts(): void
    {
        $allowed = $this->fixtures->root().'/allowed';
        mkdir($allowed, 0700, true);
        // The git dir lives outside the allowed roots (a sibling of $allowed).
        $outside = $this->fixtures->gitRepo('outside');
        $dir = $allowed.'/inside-repo';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/.git', "gitdir: {$outside}/.git\n"); // a gitfile pointing outside
        $this->allowRoots($allowed);

        $this->addAndCheck($dir);

        $this->assertCheckError('git_outside_allowed');
        $row = $this->projectRow($this->lastProjectId);
        $this->assertNull($row['git_branch'], 'no commit facts are stored for a repository whose data lies outside the allowed locations');
        $this->assertNull($row['git_last_commit_at'], 'no commit facts are stored for a repository whose data lies outside the allowed locations');
    }

    // ------------------------------------------------------------------

    private static function marker(string $dir): string
    {
        // The marker's fallback path is derived from its cwd (the project path).
        return '/tmp/pp-marker-'.substr(hash('sha256', $dir), 0, 20).'.log';
    }

    /** The executable marker script (it records to the log for its cwd). */
    private static function markerScript(): string
    {
        return __DIR__.'/../../Support/bin/marker';
    }

    private static function config(string $dir, string $key, string $value): void
    {
        $process = new Process(
            ['git', 'config', $key, $value],
            $dir,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(60);
        $process->mustRun();
    }

    private function git(string $cwd, array $args): string
    {
        $process = new Process(
            array_merge(['git'], $args),
            $cwd,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(60);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function allow(string ...$dirs): void
    {
        config(['project-portfolio.allowed_roots' => implode(':', $dirs)]);
    }

    private function pointGitAtTheRealGit(): void
    {
        config(['project-portfolio.git_binary' => 'git']);
    }

    private function pointGitAtTheLoggingWrapper(string $dir): void
    {
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
        // The wrapper's fallback log is derived from its cwd ($PWD = $dir);
        // remember it so tearDown removes it.
        $this->logPaths[] = $this->logPathFor($dir);
    }

    /** The wrapper log for a call whose cwd is $cwd (the fallback derives it from $PWD). */
    private function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    private function clearMarker(string $dir): void
    {
        @unlink(self::marker($dir));
    }

    private function markerRan(string $dir): bool
    {
        return is_file(self::marker($dir));
    }

    private function assertNoStatusOrLogIn(string $dir, string $message): void
    {
        $log = $this->logPathFor($dir);
        $content = is_file($log) ? (string) file_get_contents($log) : '';
        $this->assertStringNotContainsString('status --porcelain', $content, $message);
        $this->assertStringNotContainsString('log -1', $content, $message);
    }
}
