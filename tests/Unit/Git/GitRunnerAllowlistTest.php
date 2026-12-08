<?php

namespace Tests\Unit\Git;

use ClarionApp\ProjectPortfolio\Git\GitCommand;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-S6: `GitRunner` is the only process launcher. With `git_binary` pointed
 * at the logging wrapper (which records the arguments and environment git
 * sees, then runs the real git), every allowlisted call (contracts/scan.md
 * "Allowed calls") must start git with exactly the common prefix
 * (`--work-tree=<P>` always, `--git-dir=<G>` once verified), its arguments,
 * and the replaced environment; any subcommand outside the allowlist must
 * throw before a process starts (the wrapper log stays empty).
 */
class GitRunnerAllowlistTest extends TestCase
{
    private ProjectFixtures $fixtures;

    /** The wrapper log paths this test reads, removed in tearDown. */
    private array $logPaths = [];

    /** The init --bare target the test creates in the system temp dir, removed in tearDown. */
    private ?string $initTarget = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        // The init --bare call uses the system temp dir as its cwd, so its
        // wrapper log path is shared across tests; start from a clean slate.
        @unlink($this->initLogPath());
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        if ($this->initTarget !== null) {
            $this->removeTree($this->initTarget);
        }
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_the_detection_rev_parse_starts_git_with_the_prefix_and_no_git_dir(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();

        $runner->run(GitCommand::revParse(), $path);

        [$args, $env] = $this->entryFor($path, 'rev-parse --path-format=absolute');
        $this->assertSame(
            $this->prefix($path, gitDir: null)
            .'rev-parse --path-format=absolute --show-toplevel --git-dir --git-common-dir',
            $args,
            'the detection rev-parse carries the prefix without --git-dir (it is not verified yet)'
        );
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_the_filter_enumeration_starts_git_with_the_prefix_and_no_git_dir(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();

        $runner->run(GitCommand::filterDrivers(), $path);

        [$args, $env] = $this->entryFor($path, 'config --includes --name-only');
        $this->assertSame(
            $this->prefix($path, gitDir: null).'config --includes --name-only --get-regexp ^filter\.',
            $args,
            'the filter enumeration carries the prefix without --git-dir'
        );
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_count_objects_starts_git_with_the_verified_git_dir(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $runner->run(GitCommand::countObjects(), $path, $repo);

        [$args, $env] = $this->entryFor($path, 'count-objects -v');
        $this->assertSame($this->prefix($path, $path.'/.git').'count-objects -v', $args);
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_status_starts_git_with_the_verified_git_dir_and_its_arguments(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $runner->run(GitCommand::status(), $path, $repo);

        [$args, $env] = $this->entryFor($path, 'status --porcelain=v2');
        $this->assertSame(
            $this->prefix($path, $path.'/.git')
            .'status --porcelain=v2 --branch -z --ignore-submodules=all --no-renames --untracked-files=normal',
            $args
        );
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_last_commit_starts_git_with_the_verified_git_dir_and_its_arguments(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $runner->run(GitCommand::lastCommit(), $path, $repo);

        [$args, $env] = $this->entryFor($path, 'log -1');
        $this->assertSame(
            $this->prefix($path, $path.'/.git').'log -1 --no-show-signature --format=%H%x00%ct%x00%s',
            $args
        );
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_commit_count_starts_git_with_the_verified_git_dir_and_its_arguments(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $runner->run(GitCommand::commitCount(1750000000), $path, $repo);

        [$args, $env] = $this->entryFor($path, 'rev-list --count');
        $this->assertSame(
            $this->prefix($path, $path.'/.git').'rev-list --count --since-as-filter=1750000000 HEAD',
            $args
        );
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_ls_files_starts_git_with_the_verified_git_dir_and_the_exclusions(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);
        $exclusions = ['**/vendor/**', '**/node_modules/**'];

        $runner->run(GitCommand::lsFiles($exclusions), $path, $repo);

        [$args, $env] = $this->entryFor($path, 'ls-files -z');
        $this->assertSame(
            $this->prefix($path, $path.'/.git')
            .'ls-files -z --cached --others --exclude-standard -- . **/vendor/** **/node_modules/**',
            $args
        );
        $this->assertContractEnv($env, dirname($path));
    }

    public function test_the_temp_bare_init_starts_git_in_the_system_temp_dir_without_git_dir_or_work_tree(): void
    {
        $this->pointGitAtTheLoggingWrapper(sys_get_temp_dir());
        $runner = new GitRunner();
        $target = $this->initTarget = sys_get_temp_dir().'/pp-init-target-'.bin2hex(random_bytes(4));

        $runner->run(GitCommand::initBare($target), sys_get_temp_dir());

        [$args, $env] = $this->entryFor(sys_get_temp_dir(), 'init --bare -q');
        // The -c overrides and environment apply; --git-dir and --work-tree do not.
        $this->assertSame(
            $this->prefixCOnly().'init --bare -q '.$target,
            $args
        );
        // The ceiling for the init call is implementation-defined (there is no
        // project <P>); assert the rest of the contract environment.
        $this->assertContractEnv($env);
        $this->assertStringNotContainsString('--git-dir', $args);
        $this->assertStringNotContainsString('--work-tree', $args);
    }

    public function test_the_replaced_environment_neutralises_the_inherited_git_variables(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $runner->run(GitCommand::status(), $path, $repo);

        [, $env] = $this->entryFor($path, 'status --porcelain=v2');
        // The contract variables are set to their fixed values, overriding any
        // inherited value (a test-set GIT_CONFIG_GLOBAL or HOME cannot leak).
        $this->assertSame('1', $env['GIT_CONFIG_NOSYSTEM'] ?? null);
        $this->assertSame('/dev/null', $env['GIT_CONFIG_GLOBAL'] ?? null);
        $this->assertSame('0', $env['GIT_OPTIONAL_LOCKS'] ?? null);
        $this->assertSame('0', $env['GIT_TERMINAL_PROMPT'] ?? null);
        $this->assertSame('1', $env['GIT_NO_LAZY_FETCH'] ?? null);
        $this->assertSame('cat', $env['GIT_PAGER'] ?? null);
        $this->assertSame('cat', $env['PAGER'] ?? null);
        $this->assertSame('0', $env['GIT_DISCOVERY_ACROSS_FILESYSTEM'] ?? null);
        $this->assertSame('C', $env['LC_ALL'] ?? null);
        $this->assertSame('UTC', $env['TZ'] ?? null);
        // The ceiling is the parent of the project, so git never walks up.
        $this->assertSame(dirname($path), $env['GIT_CEILING_DIRECTORIES'] ?? null);
        // PATH is the worker's (the inherited PATH).
        $this->assertSame(getenv('PATH'), $env['PATH'] ?? null);
    }

    public function test_the_temporary_home_is_gone_afterwards(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $runner->run(GitCommand::status(), $path, $repo);
        [, $env] = $this->entryFor($path, 'status --porcelain=v2');
        $home = $env['HOME'] ?? null;
        $this->assertNotNull($home, 'the replaced environment names a temporary HOME');
        $this->assertSame($home, $env['XDG_CONFIG_HOME'] ?? null, 'XDG_CONFIG_HOME is the same temporary directory');
        unset($runner);
        $this->assertFalse(is_dir((string) $home), 'the temporary HOME is removed afterwards');
    }

    /**
     * Every subcommand outside the allowlist throws before a process starts:
     * the wrapper log gains no entry.
     *
     * @dataProvider disallowedCommands
     */
    public function test_disallowed_subcommands_throw_before_a_process_starts(string $subcommand, array $args): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);
        $log = $this->logPathFor($path);
        $before = is_file($log) ? filesize($log) : 0;

        $threw = false;
        try {
            $runner->run(GitCommand::raw($subcommand, $args), $path, $repo);
        } catch (\Throwable) {
            $threw = true;
        }
        $this->assertTrue($threw, "{$subcommand} is not on the allowlist and must throw before a process starts");

        $after = is_file($log) ? filesize($log) : 0;
        $this->assertSame($before, $after, "no process may start for {$subcommand} (the wrapper log is unchanged)");
    }

    /** @return list<array{0:string,1:list<string>}> */
    public static function disallowedCommands(): array
    {
        return [
            'fetch' => ['fetch', []],
            'pull' => ['pull', []],
            'remote' => ['remote', ['add', 'origin', 'https://example.test/x']],
            'submodule' => ['submodule', ['update']],
            'gc' => ['gc', []],
            'maintenance' => ['maintenance', ['run']],
            'update-index' => ['update-index', ['--refresh']],
            'add' => ['add', ['-A']],
            'commit' => ['commit', ['-m', 'x']],
            'checkout' => ['checkout', ['main']],
            'diff' => ['diff', []],
            'status with an extra argument' => ['status', ['--porcelain=v2', '--branch', '-z', '--ignore-submodules=all', '--no-renames', '--untracked-files=normal', '--extra']],
            'init outside the temp dir' => ['init', ['--bare', '-q', '/not-the-temp-dir']],
        ];
    }

    // ------------------------------------------------------------------

    private function pointGitAtTheLoggingWrapper(string $path): void
    {
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
        $this->logPaths[] = $this->logPathFor($path);
    }

    private function verifiedRepo(string $path): GitRepository
    {
        return new GitRepository($path, $path.'/.git', $path.'/.git');
    }

    /** The wrapper log for a call whose cwd is $cwd (the fallback derives it from $PWD). */
    private function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    private function initLogPath(): string
    {
        return $this->logPathFor(sys_get_temp_dir());
    }

    /** Remove a file, symlink or tree (the init --bare target). */
    private function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->removeTree($path.'/'.$name);
        }
        @rmdir($path);
    }

    /** The common prefix (the -c overrides; --git-dir present only when $gitDir is given). */
    private function prefix(string $path, ?string $gitDir = null): string
    {
        $gitDirPart = $gitDir === null ? '' : "--git-dir={$gitDir} ";

        return '--no-pager --no-optional-locks '.$gitDirPart."--work-tree={$path} "
            .'-c core.fsmonitor=false -c core.hooksPath=/dev/null -c core.untrackedCache=false '
            .'-c core.pager=cat -c log.showSignature=false -c gc.auto=0 -c maintenance.auto=false '
            .'-c protocol.allow=never -c safe.bareRepository=explicit -c submodule.recurse=false '
            .'-c status.submoduleSummary=false -c diff.external= -c safe.directory='.$path.' ';
    }

    /** The -c overrides only (the init --bare call: no --git-dir, no --work-tree). */
    private function prefixCOnly(): string
    {
        return '-c core.fsmonitor=false -c core.hooksPath=/dev/null -c core.untrackedCache=false '
            .'-c core.pager=cat -c log.showSignature=false -c gc.auto=0 -c maintenance.auto=false '
            .'-c protocol.allow=never -c safe.bareRepository=explicit -c submodule.recurse=false '
            .'-c status.submoduleSummary=false -c diff.external= -c safe.directory= ';
    }

    /**
     * Read the wrapper log for a call in $cwd and return the (args, env) of
     * the entry whose args contain $needle.
     *
     * @return array{0:string,1:array<string,string>}
     */
    private function entryFor(string $cwd, string $needle): array
    {
        $log = $this->logPathFor($cwd);
        $this->assertFileExists($log, "the wrapper must log the call in {$log}");
        $entries = $this->parseLog((string) file_get_contents($log));
        foreach ($entries as $entry) {
            if (str_contains($entry['args'], $needle)) {
                return [$entry['args'], $entry['env']];
            }
        }
        $this->fail("no wrapper-log entry contains {$needle}");
    }

    /** Split the wrapper log into entries (an args line plus its env block). */
    private function parseLog(string $log): array
    {
        $entries = [];
        $current = null;
        foreach (explode("\n", $log) as $line) {
            if (str_starts_with($line, 'args: ')) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = ['args' => substr($line, 6), 'env' => []];
                continue;
            }
            if ($current !== null && str_contains($line, '=')) {
                $current['env'][$this->envKey($line)] = $this->envValue($line);
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }

    private function envKey(string $line): string
    {
        return substr($line, 0, (int) strpos($line, '='));
    }

    private function envValue(string $line): string
    {
        return substr($line, (int) strpos($line, '=') + 1);
    }

    /**
     * Assert the replaced environment's contract values. $ceiling is the
     * expected GIT_CEILING_DIRECTORIES (the parent of the project); when null
     * the ceiling is not asserted (the init call has no project).
     */
    private function assertContractEnv(array $env, ?string $ceiling = null): void
    {
        $this->assertSame('1', $env['GIT_CONFIG_NOSYSTEM'] ?? null, 'GIT_CONFIG_NOSYSTEM');
        $this->assertSame('/dev/null', $env['GIT_CONFIG_GLOBAL'] ?? null, 'GIT_CONFIG_GLOBAL');
        $this->assertSame('0', $env['GIT_OPTIONAL_LOCKS'] ?? null, 'GIT_OPTIONAL_LOCKS');
        $this->assertSame('0', $env['GIT_TERMINAL_PROMPT'] ?? null, 'GIT_TERMINAL_PROMPT');
        $this->assertSame('1', $env['GIT_NO_LAZY_FETCH'] ?? null, 'GIT_NO_LAZY_FETCH');
        $this->assertSame('cat', $env['GIT_PAGER'] ?? null, 'GIT_PAGER');
        $this->assertSame('cat', $env['PAGER'] ?? null, 'PAGER');
        if ($ceiling !== null) {
            $this->assertSame($ceiling, $env['GIT_CEILING_DIRECTORIES'] ?? null, 'GIT_CEILING_DIRECTORIES is the parent of the project');
        }
        $this->assertSame('0', $env['GIT_DISCOVERY_ACROSS_FILESYSTEM'] ?? null, 'GIT_DISCOVERY_ACROSS_FILESYSTEM');
        $this->assertSame('C', $env['LC_ALL'] ?? null, 'LC_ALL');
        $this->assertSame('UTC', $env['TZ'] ?? null, 'TZ');
        $this->assertArrayHasKey('HOME', $env, 'the replaced environment names a temporary HOME');
        $this->assertArrayHasKey('XDG_CONFIG_HOME', $env, 'the replaced environment names a temporary XDG_CONFIG_HOME');
        $this->assertSame(getenv('PATH'), $env['PATH'] ?? null, 'PATH is the worker PATH');
    }
}
