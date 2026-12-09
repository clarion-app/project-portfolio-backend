<?php

namespace Tests\Feature\Support;

use ClarionApp\ProjectPortfolio\Git\GitRunner;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Support\GitRepoBuilder;
use Tests\TestCase;

/**
 * The real-repository builder does what each method says, checked with
 * plain `git` run by the test (never by the builder), and its two git
 * wrappers behave as the note tests need them to: `git-sleep-for` delays
 * only the subcommands it is told to, and `git-commit-on-log` adds exactly
 * one commit at the first `log` call. Both wrappers are driven through the
 * package's own `GitRunner` (hardened prefix, replaced environment) as well.
 *
 * Needs the git program with SHA-256 object format support; without it
 * these tests fail rather than skip.
 */
class GitRepoBuilderSelfTest extends TestCase
{
    private GitRepoBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $version = new Process(['git', '--version']);
        $version->run();
        $this->assertSame(0, $version->getExitCode(), 'the git program is required');

        $this->builder = new GitRepoBuilder();
    }

    protected function tearDown(): void
    {
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function commits_carry_the_subject_and_files_with_fixed_increasing_dates(): void
    {
        $dir = $this->builder->repo('dated');

        $first = $this->builder->commit($dir, 'Add the parser', ['src/parser.php' => '<?php // parser']);
        $second = $this->builder->commit($dir, 'Remove the readme', ['README.md' => null]);

        $this->assertSame($second, $this->git($dir, ['rev-parse', 'HEAD']), 'the new head is returned');
        $this->assertSame($first, $this->git($dir, ['rev-parse', 'HEAD~1']));
        $this->assertSame('Remove the readme', $this->git($dir, ['log', '-1', '--format=%s']));
        $this->assertSame('Add the parser', $this->git($dir, ['log', '-1', '--format=%s', $first]));
        $this->assertSame('<?php // parser', $this->git($dir, ['show', $first.':src/parser.php']));
        $this->assertSame('', $this->git($dir, ['ls-files', 'README.md']), 'a null content removes the file');

        $dates = array_map('intval', explode("\n", $this->git($dir, ['log', '--format=%ct'])));
        $this->assertCount(3, $dates);
        $this->assertTrue($dates[0] > $dates[1] && $dates[1] > $dates[2], 'each commit is dated after the one before');
        $this->assertSame(
            $this->git($dir, ['log', '--format=%at']),
            $this->git($dir, ['log', '--format=%ct']),
            'author and committer dates are the same fixed dates'
        );
        $this->assertSame('Fixture Author <fixture@example.test>', $this->git($dir, ['log', '-1', '--format=%an <%ae>']));

        $again = new GitRepoBuilder();
        try {
            $copy = $again->repo('dated');
            $again->commit($copy, 'Add the parser', ['src/parser.php' => '<?php // parser']);
            $this->assertSame($first, $this->git($copy, ['rev-parse', 'HEAD']), 'the same steps give the same commit ids');
        } finally {
            $again->cleanup();
        }
    }

    #[Test]
    public function reset_amend_and_rebase_rewrite_history_around_a_shared_commit(): void
    {
        $dir = $this->builder->repo('rewritten');
        $shared = $this->builder->commit($dir, 'Shared work', ['shared.txt' => 'shared']);
        $a = $this->builder->commit($dir, 'Commit A', ['a.txt' => 'a']);
        $b = $this->builder->commit($dir, 'Commit B', ['b.txt' => 'b']);

        // Rebase B onto the shared commit, dropping A.
        $rebased = $this->builder->rebaseOnto($dir, $shared, $a);
        $this->assertSame($rebased, $this->git($dir, ['rev-parse', 'HEAD']));
        $this->assertNotSame($b, $rebased, 'B was rewritten');
        $this->assertSame('Commit B', $this->git($dir, ['log', '-1', '--format=%s']));
        $this->assertSame($shared, $this->git($dir, ['rev-parse', 'HEAD~1']), 'the rewritten commit sits on the shared one');
        $this->assertSame($shared, $this->git($dir, ['merge-base', $b, $rebased]), 'old and new history share the commit');
        $this->assertNotSame(0, $this->exit($dir, ['merge-base', '--is-ancestor', $b, $rebased]), 'the old head is not an ancestor');
        $this->assertSame('main', $this->git($dir, ['symbolic-ref', '--short', 'HEAD']), 'still on the branch');

        // Amend the rewritten commit.
        $amended = $this->builder->amend($dir, 'Commit B, amended');
        $this->assertNotSame($rebased, $amended);
        $this->assertSame('Commit B, amended', $this->git($dir, ['log', '-1', '--format=%s']));
        $this->assertSame($shared, $this->git($dir, ['rev-parse', 'HEAD~1']));

        // Reset hard back to the shared commit.
        file_put_contents($dir.'/dirty.txt', 'uncommitted');
        $this->builder->resetHard($dir, $shared);
        $this->assertSame($shared, $this->git($dir, ['rev-parse', 'HEAD']));
        $this->assertFileDoesNotExist($dir.'/b.txt', 'the work tree follows the reset');
        $this->assertSame('main', $this->git($dir, ['symbolic-ref', '--short', 'HEAD']));
    }

    #[Test]
    public function a_forgotten_commit_no_longer_exists(): void
    {
        $dir = $this->builder->repo('forgotten');
        $base = $this->git($dir, ['rev-parse', 'HEAD']);
        $gone = $this->builder->commit($dir, 'Soon gone', ['gone.txt' => 'gone']);
        $this->assertSame(0, $this->exit($dir, ['cat-file', '-e', $gone.'^{commit}']), 'premise: the commit exists');

        $this->builder->resetHard($dir, $base);
        $this->builder->forgetCommit($dir, $gone);

        $this->assertNotSame(0, $this->exit($dir, ['cat-file', '-e', $gone.'^{commit}']), 'the commit no longer exists');
        $this->assertNotSame(0, $this->exit($dir, ['rev-parse', '--verify', '--quiet', $gone.'^{commit}']));
        $this->assertSame($base, $this->git($dir, ['rev-parse', 'HEAD']), 'the branch is untouched');
    }

    #[Test]
    public function detach_branch_checkout_and_merge(): void
    {
        $dir = $this->builder->repo('merged');
        $start = $this->git($dir, ['rev-parse', 'HEAD']);
        $this->builder->branch($dir, 'feature');
        $this->builder->checkout($dir, 'feature');
        $this->assertSame('feature', $this->git($dir, ['symbolic-ref', '--short', 'HEAD']));
        $onFeature = $this->builder->commit($dir, 'Feature work', ['feature.txt' => 'f']);
        $this->builder->checkout($dir, 'main');
        $onMain = $this->builder->commit($dir, 'Main work', ['main.txt' => 'm']);

        $merge = $this->builder->merge($dir, 'feature', 'Merge the feature');
        $this->assertSame($merge, $this->git($dir, ['rev-parse', 'HEAD']));
        $this->assertSame('Merge the feature', $this->git($dir, ['log', '-1', '--format=%s']));
        $this->assertSame($onMain.' '.$onFeature, $this->git($dir, ['log', '-1', '--format=%P']), 'a merge commit with both parents');

        $this->builder->detach($dir, $start);
        $this->assertNotSame(0, $this->exit($dir, ['symbolic-ref', '-q', 'HEAD']), 'HEAD is detached');
        $this->assertSame($start, $this->git($dir, ['rev-parse', 'HEAD']));
    }

    #[Test]
    public function binary_secret_ignored_and_linked_files_are_what_they_claim(): void
    {
        $dir = $this->builder->repo('files');

        $this->builder->binaryFile($dir, 'assets/logo.bin');
        $this->builder->commit($dir, 'Add a binary');
        $this->assertSame("-\t-\tassets/logo.bin", $this->git($dir, ['show', '--numstat', '--format=', 'HEAD']), 'git sees a binary file');

        $secrets = $this->builder->writeSecrets($dir, 'config');
        $this->assertSame(['config/.env', 'config/id_rsa', 'config/server.pem'], $secrets);
        foreach ($secrets as $secret) {
            $this->assertFileExists($dir.'/'.$secret);
        }
        $this->assertSame('?? config/', $this->git($dir, ['status', '--porcelain', '--untracked-files=normal']), 'uncommitted until committed');
        $this->builder->commit($dir, 'Commit the secrets');
        $this->assertSame(implode("\n", $secrets), $this->git($dir, ['ls-files', 'config']), 'committed');
        $uncommitted = $this->builder->writeSecrets($dir);
        $this->assertSame(['.env', 'id_rsa', 'server.pem'], $uncommitted);

        $ignored = $this->builder->ignoredFile($dir, 'debug.log');
        $this->assertSame('debug.log', $ignored);
        $this->assertSame(0, $this->exit($dir, ['check-ignore', '-q', 'debug.log']), 'git ignores it');
        $status = $this->git($dir, ['status', '--porcelain', '--untracked-files=normal']);
        $this->assertStringNotContainsString('debug.log', $status, 'an ignored file is not untracked');
        $this->assertStringNotContainsString('.gitignore', $status, 'no tracked or untracked ignore file was added');

        [$link, $target] = $this->builder->symlinkOutside($dir, 'outside-notes.md');
        $this->assertSame('outside-notes.md', $link);
        $this->assertTrue(is_link($dir.'/'.$link));
        $this->assertSame($target, readlink($dir.'/'.$link));
        $this->assertFileExists($target);
        $this->assertFalse(str_starts_with((string) realpath($target), (string) realpath($dir).'/'), 'the target lies outside the project');
        $this->assertStringContainsString('?? outside-notes.md', $this->git($dir, ['status', '--porcelain', '--untracked-files=normal']));
    }

    #[Test]
    public function sha256_and_commit_less_repositories(): void
    {
        $sha256 = $this->builder->sha256('sha256-repo');
        $this->assertSame('sha256', $this->git($sha256, ['rev-parse', '--show-object-format']));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->git($sha256, ['rev-parse', 'HEAD']));
        $next = $this->builder->commit($sha256, 'A second commit', ['two.txt' => '2']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $next);

        $empty = $this->builder->noCommits('no-commits');
        $this->assertDirectoryExists($empty.'/.git');
        $this->assertNotSame(0, $this->exit($empty, ['rev-parse', '--verify', '--quiet', 'HEAD']), 'no commits yet');
        $this->assertSame('refs/heads/main', $this->git($empty, ['symbolic-ref', 'HEAD']), 'an unborn main branch');
        $this->assertSame('', $this->git($empty, ['status', '--porcelain']));
    }

    #[Test]
    public function a_hostile_repository_names_programs_that_git_runs_but_the_builder_never_ran_them(): void
    {
        $dir = $this->builder->repo('hostile', 'README.md', "hello\n");
        $this->builder->hostile($dir);

        // The builder keeps working on it without starting anything it names.
        $this->builder->commit($dir, 'After the hostile config', ['after.txt' => 'after']);
        $this->builder->checkout($dir, 'main');
        $this->assertFalse($this->builder->markerRan($dir), 'the builder never ran a program the repository names');

        $marker = $this->builder->bin('marker');
        foreach (['filter.hostile.clean', 'filter.hostile.smudge', 'diff.hostile.textconv', 'core.fsmonitor', 'core.pager', 'diff.external'] as $key) {
            $this->assertSame($marker, $this->git($dir, ['config', '--get', $key]), "{$key} names the marker");
        }
        $this->assertSame('README.md: filter: hostile', $this->git($dir, ['check-attr', 'filter', 'README.md']));
        $this->assertSame('README.md: diff: hostile', $this->git($dir, ['check-attr', 'diff', 'README.md']));

        // Each named program is live: plain git, with nothing disabled, runs it.
        file_put_contents($dir.'/README.md', "changed\n");
        $this->assertTrue($this->runsMarker($dir, ['-c', 'filter.hostile.clean=', 'status']), 'the fsmonitor runs');
        $this->assertTrue($this->runsMarker($dir, ['-c', 'core.fsmonitor=false', 'diff']), 'the clean filter or the external diff runs');
        $this->assertTrue($this->runsMarker($dir, ['-c', 'core.fsmonitor=false', '-c', 'filter.hostile.clean=', 'diff', '--no-ext-diff']), 'the textconv program runs');
        $this->assertTrue($this->runsMarker($dir, ['-c', 'core.fsmonitor=false', '-c', 'filter.hostile.clean=', 'add', 'README.md']), 'a hook runs');
    }

    #[Test]
    public function git_sleep_for_delays_only_the_configured_subcommands(): void
    {
        $dir = $this->builder->repo('sleepy');
        $this->allowRoots($this->builder->root());
        $wrapper = $this->builder->sleepFor($dir, 2, ['rev-list', 'diff']);
        $this->assertSame($wrapper, config('project-portfolio.git_binary'), 'the runner is pointed at the wrapper');

        // Through the package's runner: hardened prefix, replaced environment.
        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        [$status, $statusSeconds] = $this->timed(fn () => $runner->status($dir, $repo));
        $this->assertStringContainsString('# branch.head main', $status);
        $this->assertLessThan(1.5, $statusSeconds, 'status is not delayed');
        [$count, $countSeconds] = $this->timed(fn () => $runner->commitCount($dir, $repo, 1000000000));
        $this->assertSame(1, $count, 'the real git answered after the delay');
        $this->assertGreaterThanOrEqual(2.0, $countSeconds, 'rev-list is delayed');

        // A diff started the same way waits too.
        [$diff, $diffSeconds] = $this->timed(fn () => $this->throughWrapper($wrapper, $dir, ['diff', '--quiet']));
        $this->assertSame(0, $diff, 'the real git ran the diff');
        $this->assertGreaterThanOrEqual(2.0, $diffSeconds, 'diff is delayed');
        [$log, $logSeconds] = $this->timed(fn () => $this->throughWrapper($wrapper, $dir, ['log', '-1', '--format=%s']));
        $this->assertSame(0, $log);
        $this->assertLessThan(1.5, $logSeconds, 'log is not delayed');
    }

    #[Test]
    public function git_commit_on_log_adds_one_commit_at_the_first_log_call_only(): void
    {
        $dir = $this->builder->repo('busy');
        $before = $this->git($dir, ['rev-parse', 'HEAD']);
        $this->allowRoots($this->builder->root());
        $wrapper = $this->builder->commitOnLog($dir, 'Committed during the gather');
        $this->assertSame($wrapper, config('project-portfolio.git_binary'));

        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        $runner->status($dir, $repo);
        $this->assertSame($before, $this->git($dir, ['rev-parse', 'HEAD']), 'calls other than log commit nothing');

        $last = $runner->lastCommit($dir, $repo);
        $this->assertSame('1', $this->git($dir, ['rev-list', '--count', $before.'..HEAD']), 'one commit at the first log call');
        $this->assertSame($before, $this->git($dir, ['rev-parse', 'HEAD~1']));
        $this->assertSame('Committed during the gather', $this->git($dir, ['log', '-1', '--format=%s']));
        $this->assertStringEndsWith("\0Committed during the gather", rtrim($last, "\n"), 'the log call itself then ran on the new head');
        $this->assertSame('', $this->git($dir, ['status', '--porcelain']), 'the work tree is left clean');

        $runner->lastCommit($dir, $repo);
        $this->assertSame('1', $this->git($dir, ['rev-list', '--count', $before.'..HEAD']), 'no commit at the second log call');
        $this->assertFalse($this->builder->markerRan($dir));
    }

    // ------------------------------------------------------------------

    /** Plain git in $dir with the user's and system's config ignored; its trimmed output. */
    private function git(string $dir, array $args): string
    {
        $process = new Process(array_merge(['git'], $args), $dir, ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
        $process->setTimeout(60);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** Plain git in $dir; its exit code. */
    private function exit(string $dir, array $args): int
    {
        $process = new Process(array_merge(['git'], $args), $dir, ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
        $process->setTimeout(60);

        return (int) $process->run();
    }

    /** Whether plain git with $args, nothing disabled but what $args says, runs the marker program. */
    private function runsMarker(string $dir, array $args): bool
    {
        $log = $this->builder->root().'/marker-'.bin2hex(random_bytes(4)).'.log';
        $process = new Process(array_merge(['git'], $args), $dir, [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'PP_MARKER'         => $log,
            'GIT_PAGER'         => 'cat',
        ]);
        $process->setTimeout(60);
        $process->run();

        return is_file($log);
    }

    /**
     * Start $wrapper the way GitRunner starts git (its hardened prefix and a
     * replaced environment); its exit code.
     */
    private function throughWrapper(string $wrapper, string $dir, array $args): int
    {
        $process = new Process(
            array_merge([$wrapper, '--no-pager', '--no-optional-locks', '--git-dir='.$dir.'/.git', '--work-tree='.$dir, '-c', 'core.hooksPath=/dev/null', '-c', 'diff.external='], $args),
            $dir,
            ['PATH' => (string) getenv('PATH'), 'HOME' => $this->builder->root(), 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'LC_ALL' => 'C'],
        );
        $process->setTimeout(60);

        return (int) $process->run();
    }

    /** @return array{0: mixed, 1: float} what $action returned and how long it took */
    private function timed(callable $action): array
    {
        $began = microtime(true);
        $result = $action();

        return [$result, microtime(true) - $began];
    }
}
