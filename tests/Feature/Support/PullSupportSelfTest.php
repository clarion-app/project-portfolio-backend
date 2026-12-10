<?php

namespace Tests\Feature\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\HttpStandIn;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\SilentListener;
use Tests\Support\SshServer;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Every premise the pull tests rest on, proven with plain programs run by
 * this test (never by the code under test):
 *
 * - each PullRepoBuilder refusal case is in the state it claims;
 * - each hostile vector's control: whether plain git 2.53 runs what the
 *   repository names (or sends what it adds) — the vectors that are not
 *   live are named, and a pull test may not count them as proof;
 * - the test wrappers do what they say and nothing else;
 * - the real stand-ins (sshd, http, a silent listener) answer as real
 *   servers do;
 * - `setsid --wait timeout --kill-after` does not fork, removes git's
 *   helpers with git, and leaves no controlling terminal;
 * - the `GIT_CONFIG_COUNT` reset leaves only the account's helper.
 *
 * Needs git >= 2.40, timeout, setsid (util-linux, --wait), script and ssh:
 * without them these tests fail rather than skip. The ssh tests skip when
 * /usr/sbin/sshd is absent.
 */
class PullSupportSelfTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    /**
     * What plain git 2.53 did with each vector (hostileControl()'s `live`):
     * true = live, false = not live (kept as defence, never counted as
     * proof), null = nothing on this machine can show it.
     */
    private const LIVE = [
        'hook.reference-transaction' => true,
        'hook.post-merge'            => true,
        'hook.pre-merge-commit'      => false, // a fast-forward makes no merge commit
        'hook.post-checkout'         => false, // merge does not run it
        'hook.post-index-change'     => true,
        'core.hooksPath'             => true,
        'core.fsmonitor'             => true,
        'remote.uploadpack'          => true,
        'core.alternateRefsCommand'  => true,
        'core.sshCommand'            => true,
        'core.gitProxy'              => true,
        'credential.helper'          => true,
        'credential.url.helper'      => true,
        'credential.include'         => true,
        'core.askPass'               => true,  // asked even with GIT_TERMINAL_PROMPT=0 and no terminal
        'url.insteadOf'              => true,
        'remote.vcs'                 => true,
        'filter.new-commit'          => true,
        'merge.autoStash'            => true,
        'merge.verifySignatures'     => true,
        'diff.external'              => true,
        'core.pager'                 => false, // no terminal, no pager
        'submodule.recurse'          => true,
        'gc.auto'                    => true,
        'diff.textconv'              => true,
        'diff.command'               => true,
        'merge.driver'               => false, // a fast-forward runs no three-way merge
        'hook.config'                => false, // hook.<name>.* not honoured by 2.53 for these events
        'replace.ref'                => true,
        'fetch.bundleURI'            => true,
        'fetch.bundleURI.file'       => null,  // a file read leaves nothing to observe
        'http.proxy'                 => true,
        'remote.proxy'               => true,
        'http.extraHeader'           => true,
        'http.cookieFile'            => true,
        'http.url.sslVerify'         => null,  // needs a TLS stand-in
        'credential.username'        => null,  // nothing distinguishes the name sent
    ];

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([['git', '--version'], ['timeout', '--version'], ['setsid', '--version'], ['script', '--version'], ['ssh', '-V']] as $command) {
            $process = new Process($command);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $command[0].' is required by the pull tests');
        }
        preg_match('/git version (\d+)\.(\d+)/', $this->runCommand(['git', '--version'])->getOutput(), $m);
        $this->assertTrue(((int) $m[1] * 100 + (int) $m[2]) >= 240, 'git 2.40 or later is required');
        $this->assertStringContainsString('--wait', $this->runCommand(['setsid', '--help'])->getOutput(), 'util-linux setsid with --wait is required');

        $this->repos = new PullRepoBuilder();
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        $this->repos->cleanup();
        $this->stopStandIns();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Refusal cases.
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function refusals(): array
    {
        $cases = [];
        foreach (PullRepoBuilder::REFUSALS as $case) {
            $cases[$case] = [$case];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('refusals')]
    public function each_refusal_case_is_in_the_state_it_claims(string $case): void
    {
        $r = $this->repos->refusal($case);
        $dir = $r['dir'];
        $git = $dir.'/.git';

        if ($r['new'] !== null) {
            $this->assertSame(
                $r['new'],
                explode("\t", trim($this->git($r['remote'], ['ls-remote', $r['remote'], 'refs/heads/'.$r['branch']])))[0],
                'the pushed commit waits on the remote',
            );
        }

        switch ($case) {
            case 'diverged':
                $this->fetch($dir);
                $this->assertSame("1\t1", $this->git($dir, ['rev-list', '--left-right', '--count', 'HEAD...@{u}']), 'one ahead, one behind');
                break;
            case 'unstaged_overlap':
                $this->assertStringContainsString(' M README.md', $this->runCommand(['git', 'status', '--porcelain=v1'], $dir)->getOutput());
                $this->fetch($dir);
                $this->assertContains('README.md', $this->updatePaths($dir));
                break;
            case 'staged_overlap':
                $this->assertStringContainsString('M  README.md', $this->git($dir, ['status', '--porcelain=v1']), 'staged only');
                $this->fetch($dir);
                $this->assertContains('README.md', $this->updatePaths($dir));
                break;
            case 'untracked_in_way':
                $this->assertStringContainsString('?? new.txt', $this->git($dir, ['status', '--porcelain=v1']));
                $this->fetch($dir);
                $this->assertContains('new.txt', $this->updatePaths($dir));
                break;
            case 'ignored_in_way':
                $this->assertStringContainsString('!! debug.log', $this->git($dir, ['status', '--porcelain=v1', '--ignored']));
                $this->fetch($dir);
                $this->assertContains('debug.log', $this->updatePaths($dir));
                break;
            case 'file_where_directory':
                $this->assertStringContainsString('?? dir', $this->git($dir, ['status', '--porcelain=v1']));
                $this->assertFileExists($dir.'/dir');
                $this->fetch($dir);
                $this->assertContains('dir/file.txt', $this->updatePaths($dir));
                break;
            case 'no_upstream':
                $this->assertSame('', $this->git($dir, ['for-each-ref', '--format=%(upstream)', 'refs/heads/main']));
                break;
            case 'no_remote':
                $this->assertSame(1, $this->runCommand(['git', 'config', '--get', 'remote.origin.url'], $dir)->getExitCode(), 'no url');
                $this->assertSame('origin', $this->git($dir, ['for-each-ref', '--format=%(upstream:remotename)', 'refs/heads/main']));
                break;
            case 'upstream_local':
                $this->assertSame('.', $this->git($dir, ['for-each-ref', '--format=%(upstream:remotename)', 'refs/heads/main']));
                break;
            case 'detached':
                $this->assertSame(1, $this->runCommand(['git', 'symbolic-ref', '-q', 'HEAD'], $dir)->getExitCode(), 'HEAD is detached');
                break;
            case 'unborn_with_upstream':
                $this->assertNull($r['head'], 'no commit');
                $this->assertSame('refs/heads/main', $this->git($dir, ['symbolic-ref', 'HEAD']), 'on an unborn main');
                $this->assertSame('origin', $this->git($dir, ['config', '--get', 'branch.main.remote']));
                $this->assertSame('refs/heads/main', $this->git($dir, ['config', '--get', 'branch.main.merge']));
                break;
            case 'merge_in_progress':
                $this->assertFileExists($git.'/MERGE_HEAD');
                break;
            case 'rebase_merge':
                $this->assertDirectoryExists($git.'/rebase-merge');
                break;
            case 'rebase_apply':
                $this->assertDirectoryExists($git.'/rebase-apply');
                break;
            case 'cherry_pick':
                $this->assertFileExists($git.'/CHERRY_PICK_HEAD');
                break;
            case 'revert':
                $this->assertFileExists($git.'/REVERT_HEAD');
                break;
            case 'bisect':
                $this->assertFileExists($git.'/BISECT_LOG');
                break;
            case 'index_lock':
                $this->assertFileExists($git.'/index.lock');
                break;
            case 'upstream_deleted':
                $this->assertSame('refs/remotes/origin/feature', $this->git($dir, ['for-each-ref', '--format=%(upstream)', 'refs/heads/feature']));
                $this->assertSame('', $this->git($dir, ['ls-remote', 'origin', 'refs/heads/feature']), 'gone from the remote');
                $fetch = $this->runCommand(['git', 'fetch', 'origin', '+refs/heads/feature:refs/remotes/origin/feature'], $dir);
                $this->assertStringContainsString("couldn't find remote ref", $fetch->getErrorOutput());
                break;
            case 'force_pushed':
                $this->fetch($dir);
                $this->assertSame("1\t1", $this->git($dir, ['rev-list', '--left-right', '--count', 'HEAD...@{u}']));
                $this->assertSame(1, $this->runCommand(['git', 'merge-base', '--is-ancestor', 'HEAD', '@{u}'], $dir)->getExitCode(), 'not a fast-forward');
                break;
            case 'shallow':
                // The merge-base path: the fetch succeeds, the update is not
                // a descendant of the shallow head, and the history that
                // could show otherwise is not there.
                $this->assertSame('true', $this->git($dir, ['rev-parse', '--is-shallow-repository']));
                $this->fetch($dir);
                $this->assertSame($r['new'], $this->git($dir, ['rev-parse', '@{u}']), 'the fetch updated the tracking ref');
                $this->assertSame(1, $this->runCommand(['git', 'merge-base', '--is-ancestor', 'HEAD', '@{u}'], $dir)->getExitCode(), 'not shown to be a descendant');
                break;
            case 'shallow_update':
                // git 2.53: the fetch exits 0, warns, and leaves the
                // tracking ref where it was (no "shallow update not
                // allowed" text on this path).
                $this->assertSame('true', $this->git($dir, ['rev-parse', '--is-shallow-repository']));
                $before = $this->git($dir, ['rev-parse', 'refs/remotes/origin/main']);
                $fetch = $this->runCommand(['git', 'fetch', 'origin', '+refs/heads/main:refs/remotes/origin/main', '--no-write-fetch-head'], $dir);
                $this->assertSame(0, $fetch->getExitCode(), 'git 2.53 reports success');
                $this->assertStringContainsString('rejected refs/remotes/origin/main because shallow roots are not allowed to be updated', $fetch->getErrorOutput());
                $this->assertSame($before, $this->git($dir, ['rev-parse', 'refs/remotes/origin/main']), 'the tracking ref did not move');
                $this->assertNotSame($before, $r['new']);
                break;
            case 'partial_clone':
                // git 2.53 marks a partial clone by the remote's promisor
                // settings (repository format 1), with no extensions.partialClone.
                $this->assertSame('true', $this->git($dir, ['config', '--get', 'remote.origin.promisor']));
                $this->assertSame('blob:none', $this->git($dir, ['config', '--get', 'remote.origin.partialclonefilter']));
                break;
            case 'filtered_current':
                $this->assertSame("README.md: filter: ppcurrent", $this->git($dir, ['check-attr', 'filter', 'README.md']));
                $this->fetch($dir);
                $this->assertContains('README.md', $this->updatePaths($dir));
                break;
            case 'filtered_new':
                $this->fetch($dir);
                $this->assertSame('data.dat: filter: ppnew', $this->git($dir, ['check-attr', '--source='.$r['new'], 'filter', 'data.dat']));
                $this->assertSame('data.dat: filter: unspecified', $this->git($dir, ['check-attr', 'filter', 'data.dat']), 'not in the current attributes');
                break;
            default:
                $this->fail("no premise check for {$case}");
        }
    }

    // ------------------------------------------------------------------
    // Hostile vectors: the controls.
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function vectors(): array
    {
        $vectors = [];
        foreach (array_keys(PullRepoBuilder::VECTORS) as $vector) {
            $vectors[$vector] = [$vector];
        }

        return $vectors;
    }

    #[Test]
    public function every_vector_has_a_recorded_control_result(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(PullRepoBuilder::VECTORS), array_keys(self::LIVE));
    }

    #[Test]
    #[DataProvider('vectors')]
    public function each_vector_control_shows_whether_plain_git_honours_it(string $vector): void
    {
        $control = $this->repos->hostileControl($vector);

        $this->assertSame(
            self::LIVE[$vector],
            $control['live'],
            "{$vector}: plain git's control\n".$control['output']."\nmarkers:\n".implode("\n", $control['markers']),
        );

        if (self::LIVE[$vector] === false) {
            $this->assertSame([], $control['markers'], "{$vector}: not live, nothing ran");
        }

        // The transport vectors: what reached which server.
        switch ($vector) {
            case 'http.proxy':
            case 'remote.proxy':
                $this->assertSame([], $control['log']['remote'], 'the proxy took the traffic: the remote saw nothing');
                $this->assertTrue($control['case']['standIns']['proxy']->sawHeader('Authorization'), "the account helper's credential travelled to the repository's proxy");
                break;
            case 'credential.helper':
            case 'credential.url.helper':
            case 'credential.include':
                $this->assertNotSame([], $control['markers'], "the repository's helper was asked");
                break;
        }
    }

    // ------------------------------------------------------------------
    // Wrappers.
    // ------------------------------------------------------------------

    #[Test]
    public function git_assume_other_owner_fails_git_own_ownership_check_and_safe_directory_lifts_it(): void
    {
        $dir = $this->repos->builder()->repo('owned');
        $wrapper = $this->repos->bin('git-assume-other-owner');

        $refused = $this->runCommand([$wrapper, 'status'], $dir);
        $this->assertNotSame(0, $refused->getExitCode());
        $this->assertStringContainsString('detected dubious ownership', $refused->getErrorOutput());

        $allowed = $this->runCommand([$wrapper, '-c', 'safe.directory='.$dir, 'status'], $dir);
        $this->assertSame(0, $allowed->getExitCode(), 'with safe.directory the same call reads: the refusal is the ownership check');

        $plain = $this->runCommand(['git', 'status'], $dir);
        $this->assertSame(0, $plain->getExitCode(), 'plain git (no wrapper) reads the same repository');
    }

    #[Test]
    public function git_slow_fetch_delays_only_fetch(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $wrapper = $this->repos->slowFetch($dir, 2);
        $this->assertSame($wrapper, config('project-portfolio.git_binary'));

        $start = microtime(true);
        $this->assertSame(0, $this->runCommand([$wrapper, 'status'], $dir)->getExitCode());
        $this->assertLessThan(1.5, microtime(true) - $start, 'status is not delayed');
        $this->assertSame([], $this->repos->slowFetchLog($dir));

        $start = microtime(true);
        $this->assertSame(0, $this->runCommand([$wrapper, '-c', 'gc.auto=0', 'fetch', '-q', 'origin'], $dir)->getExitCode());
        $this->assertGreaterThanOrEqual(2.0, microtime(true) - $start, 'fetch waits');

        $log = $this->repos->slowFetchLog($dir);
        $this->assertCount(2, $log);
        $this->assertMatchesRegularExpression('/^start \d+\.\d+ \d+$/', $log[0]);
        $this->assertMatchesRegularExpression('/^end \d+\.\d+ \d+$/', $log[1]);
    }

    #[Test]
    public function git_timed_logs_every_process_says_whose_it_is_and_delays_only_the_chosen_subcommands(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $wrapper = $this->repos->timed($dir, 2, ['status']);
        $this->assertSame($wrapper, config('project-portfolio.git_binary'));

        $start = microtime(true);
        $this->assertSame(0, $this->runCommand([$wrapper, 'rev-parse', 'HEAD'], $dir)->getExitCode());
        $this->assertLessThan(1.5, microtime(true) - $start, 'rev-parse is not delayed');

        $start = microtime(true);
        $this->assertSame(0, $this->runCommand([$wrapper, '-c', 'safe.directory='.$dir, 'status', '--porcelain'], $dir)->getExitCode());
        $this->assertGreaterThanOrEqual(2.0, microtime(true) - $start, 'status waits');

        $failed = $this->runCommand([$wrapper, 'rev-parse', '--verify', '--quiet', 'refs/heads/no-such-branch'], $dir);
        $this->assertSame(1, $failed->getExitCode(), 'git\'s own exit status is kept');

        $log = $this->repos->timedLog($dir);
        $this->assertSame([['pull', 'rev-parse'], ['scan', 'status'], ['pull', 'rev-parse']], array_map(static fn (array $p): array => [$p['who'], $p['sub']], $log));
        foreach ($log as $process) {
            $this->assertNotNull($process['end'], 'every process\'s end is logged');
            $this->assertGreaterThanOrEqual($process['start'], $process['end']);
        }
        $this->assertGreaterThanOrEqual(2.0, $log[1]['end'] - $log[1]['start'], 'the delay lies between start and end');
        $this->assertLessThanOrEqual($log[1]['start'], $log[0]['end'], 'processes are in start order');
    }

    #[Test]
    public function git_trace2_records_the_housekeeping_children_git_starts(): void
    {
        // Plain git with the repository's `gc.auto=1`: the merge starts
        // `maintenance run --auto` itself, from its exec path; the trace's
        // child_start events show it although no git_binary wrapper sees it.
        $case = $this->repos->hostileCase('gc.auto');
        $dir = $case['dir'];
        $wrapper = $this->repos->trace2($dir);
        $this->assertSame($wrapper, config('project-portfolio.git_binary'));

        $this->assertSame(0, $this->runCommand([$wrapper, 'fetch', '-q', 'origin'], $dir)->getExitCode());
        $this->assertSame(0, $this->runCommand([$wrapper, 'merge', '-q', '--ff-only', '@{u}'], $dir)->getExitCode());
        $this->assertTrue($this->repos->trace2Seen($dir), 'the wrapper turned the trace on inside the process it ran');
        $this->assertNotSame([], PullRepoBuilder::housekeeping($this->repos->trace2Children($dir)), 'plain git started a housekeeping child');

        // The same, with housekeeping turned off on the command line: no
        // such child (so the trace's silence means none ran).
        $other = $this->repos->hostileCase('gc.auto');
        $this->repos->trace2($other['dir']);
        $this->assertSame(0, $this->runCommand([$wrapper, '-c', 'gc.auto=0', '-c', 'maintenance.auto=false', 'fetch', '-q', '--no-auto-gc', '--no-auto-maintenance', 'origin'], $other['dir'])->getExitCode());
        $this->assertSame(0, $this->runCommand([$wrapper, '-c', 'gc.auto=0', '-c', 'maintenance.auto=false', 'merge', '-q', '--ff-only', '@{u}'], $other['dir'])->getExitCode());
        $this->assertTrue($this->repos->trace2Seen($other['dir']), 'premise: the trace was on');
        $this->assertNotSame([], $this->repos->trace2Children($other['dir']), 'premise: the fetch\'s own children are recorded');
        $this->assertSame([], PullRepoBuilder::housekeeping($this->repos->trace2Children($other['dir'])), 'no housekeeping child with it turned off');
    }

    #[Test]
    public function git_lock_on_merge_leaves_the_index_lock_after_a_timed_out_merge(): void
    {
        $r = $this->repos->refusal('diverged');
        $dir = $this->repos->clone($r['remote'], 'lock-on-merge');
        $this->repos->pushCommits($r['pusher']);
        $this->fetch($dir);
        $wrapper = $this->repos->lockOnMerge($dir, 30);

        $start = microtime(true);
        $merge = $this->runCommand(['timeout', '-k', '1', '2', $wrapper, 'merge', '--ff-only', '@{u}'], $dir);
        $this->assertSame(124, $merge->getExitCode(), 'the time limit stopped the merge');
        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertFileExists($dir.'/.git/index.lock', 'the lock is left behind');

        $other = $this->runCommand([$wrapper, 'status', '--porcelain'], $dir);
        $this->assertSame(0, $other->getExitCode(), 'other subcommands run at once');
        unlink($dir.'/.git/index.lock');
    }

    #[Test]
    public function git_act_on_acts_once_at_its_trigger(): void
    {
        $dir = $this->repos->builder()->repo('act-on');
        $before = $this->repos->head($dir);
        $wrapper = $this->repos->actOn($dir, 'diff', 'commit', '', 'Committed by the user', '--name-only');

        $this->runCommand([$wrapper, 'log', '-1'], $dir);
        $this->runCommand([$wrapper, 'diff'], $dir);
        $this->assertSame($before, $this->repos->head($dir), 'no action before the trigger with its required argument');
        $this->assertFalse($this->repos->actedOn($dir));

        $this->runCommand([$wrapper, 'diff', '--name-only'], $dir);
        $after = $this->repos->head($dir);
        $this->assertNotSame($before, $after, 'the action ran at the trigger');
        $this->assertSame('Committed by the user', $this->git($dir, ['log', '-1', '--format=%s']));
        $this->assertTrue($this->repos->actedOn($dir));

        $this->runCommand([$wrapper, 'diff', '--name-only'], $dir);
        $this->assertSame($after, $this->repos->head($dir), 'exactly once');

        // The other actions, each once at its trigger.
        $write = $this->repos->builder()->repo('act-write');
        $this->repos->actOn($write, 'status', 'write', 'README.md', "written by the user\n");
        $this->runCommand([$wrapper, 'status'], $write);
        $this->assertSame("written by the user\n", file_get_contents($write.'/README.md'));

        $add = $this->repos->builder()->repo('act-add');
        file_put_contents($add.'/README.md', "changed\n");
        $this->repos->actOn($add, 'status', 'add', 'README.md');
        $this->runCommand([$wrapper, 'status'], $add);
        $this->assertStringContainsString('M  README.md', $this->git($add, ['status', '--porcelain=v1']), 'staged');

        $stage = $this->repos->builder()->repo('act-stage');
        $this->repos->actOn($stage, 'status', 'stage', 'README.md', "staged by the user\n");
        $this->runCommand([$wrapper, 'status'], $stage);
        $this->assertSame("staged by the user\n", file_get_contents($stage.'/README.md'));
        $this->assertStringContainsString('M  README.md', $this->git($stage, ['status', '--porcelain=v1']), 'written and staged');

        $lock = $this->repos->builder()->repo('act-lock');
        $this->repos->actOn($lock, 'status', 'lock');
        $this->runCommand([$wrapper, 'status'], $lock);
        $this->assertFileExists($lock.'/.git/index.lock');
        unlink($lock.'/.git/index.lock');

        $lockRef = $this->repos->builder()->repo('act-lockref');
        $this->repos->actOn($lockRef, 'status', 'lockref', 'refs/heads/main');
        $this->runCommand([$wrapper, 'status'], $lockRef);
        $this->assertFileExists($lockRef.'/.git/refs/heads/main.lock', 'the branch ref lock was created');
        $this->assertFileDoesNotExist($lockRef.'/.git/index.lock', 'only the branch ref lock');
        unlink($lockRef.'/.git/refs/heads/main.lock');

        $mode = $this->repos->builder()->repo('act-chmod');
        $this->repos->actOn($mode, 'status', 'chmod', 'README.md', '0400');
        $this->runCommand([$wrapper, 'status'], $mode);
        $this->assertSame(0400, fileperms($mode.'/README.md') & 0777);
    }

    #[Test]
    public function setsid_timeout_does_not_fork_and_removes_git_helpers_with_git(): void
    {
        $slow = HttpStandIn::slow(30);
        try {
            $dir = $this->repos->builder()->repo('slow-fetch');
            $this->git($dir, ['remote', 'add', 'origin', $slow->url()]);
            $timeout = $this->repos->timeoutLogging($dir);

            $process = new Process(['setsid', '--wait', $timeout, '-k', '2', '3', 'git', 'fetch', 'origin'], $dir, ['GIT_TERMINAL_PROMPT' => '0']);
            $process->setTimeout(30);
            $start = microtime(true);
            $process->start();
            $pid = $process->getPid();
            $process->wait();
            $elapsed = microtime(true) - $start;

            $this->assertSame(124, $process->getExitCode(), 'timeout ended the fetch');
            $this->assertLessThan(5.5, $elapsed, 'within 3 + 2 s');
            $this->assertSame([], StandInProcess::naming('127.0.0.1:'.$slow->port().'/'), 'no git-remote-http is left');

            $log = $this->repos->timeoutLog($dir);
            $this->assertCount(1, $log);
            $this->assertStringStartsWith('pid: '.$pid.' args: -k 2 3 git fetch origin', $log[0], 'timeout runs with the pid Symfony started: setsid did not fork');
        } finally {
            $slow->stop();
        }
    }

    #[Test]
    public function under_setsid_no_controlling_terminal_even_inside_a_pseudo_terminal(): void
    {
        $dir = $this->repos->builder()->repo('tty');
        $probe = $this->repos->ttyProbe($dir);

        $control = $this->runCommand(['script', '-qec', escapeshellarg($probe).' --version', '/dev/null'], $dir);
        $this->assertSame(0, $control->getExitCode());
        $this->assertSame(['tty: open'], $this->repos->ttyLog($dir), 'premise: under script the process has a controlling terminal');

        $detached = $this->runCommand(['script', '-qec', 'setsid --wait '.escapeshellarg($probe).' --version', '/dev/null'], $dir);
        $this->assertSame(0, $detached->getExitCode());
        $this->assertSame(['tty: open', 'tty: none'], $this->repos->ttyLog($dir), 'under setsid /dev/tty cannot be opened');
    }

    #[Test]
    public function the_git_config_count_reset_leaves_only_the_account_helper(): void
    {
        $dir = $this->repos->builder()->repo('helpers');
        $repoLog = $this->repos->root().'/repo-helper.log';
        $accountLog = $this->repos->root().'/account-helper.log';
        $this->git($dir, ['config', 'credential.helper', '!f() { echo repo >> '.$repoLog.'; echo username=repo-user; echo password=REPO-SECRET; }; f']);
        $account = '!f() { echo account >> '.$accountLog.'; echo username='.PullRepoBuilder::ACCOUNT_USER.'; echo password='.PullRepoBuilder::ACCOUNT_SECRET.'; }; f';
        $input = "protocol=https\nhost=example.test\n\n";

        $control = $this->runCommand(['git', 'credential', 'fill'], $dir, [], $input);
        $this->assertSame(0, $control->getExitCode());
        $this->assertFileExists($repoLog, "premise: without the reset the repository's helper answers");
        unlink($repoLog);

        $reset = $this->runCommand(['git', 'credential', 'fill'], $dir, [
            'GIT_CONFIG_COUNT'   => '2',
            'GIT_CONFIG_KEY_0'   => 'credential.helper',
            'GIT_CONFIG_VALUE_0' => '',
            'GIT_CONFIG_KEY_1'   => 'credential.helper',
            'GIT_CONFIG_VALUE_1' => $account,
        ], $input);
        $this->assertSame(0, $reset->getExitCode(), $reset->getErrorOutput());
        $this->assertFileDoesNotExist($repoLog, "the repository's helper did not run");
        $this->assertFileExists($accountLog, "the account's helper ran");
        $this->assertStringContainsString('password='.PullRepoBuilder::ACCOUNT_SECRET, $reset->getOutput());
    }

    // ------------------------------------------------------------------
    // Stand-ins.
    // ------------------------------------------------------------------

    #[Test]
    public function the_ssh_server_lets_in_only_a_known_host_with_a_key_that_needs_no_prompt(): void
    {
        $sshd = SshServer::start();
        try {
            $remote = $this->repos->bareRemote('ssh-remote');
            $target = [$sshd->wrapper(), '-o', 'BatchMode=yes', '-p', (string) $sshd->port(), $sshd->user().'@127.0.0.1'];

            $sshd->useKey('good');
            $sshd->knowHost();
            $ok = $this->runCommand(array_merge(['setsid', '--wait'], $target, ['echo', 'ok']));
            $this->assertSame(0, $ok->getExitCode(), $ok->getErrorOutput()."\n".$sshd->log());
            $this->assertSame('ok', trim($ok->getOutput()));

            $clone = $this->runCommand(['setsid', '--wait', 'git', 'clone', '-q', $sshd->url($remote), $this->repos->root().'/over-ssh'], null, [
                'GIT_SSH_COMMAND' => escapeshellarg($sshd->wrapper()).' -o BatchMode=yes',
            ]);
            $this->assertSame(0, $clone->getExitCode(), 'git reaches the bare repository over ssh: '.$clone->getErrorOutput());

            $sshd->forgetHost();
            $unknown = $this->runCommand(array_merge(['setsid', '--wait'], $target, ['echo', 'ok']));
            $this->assertNotSame(0, $unknown->getExitCode());
            $this->assertStringContainsString('Host key verification failed', $unknown->getErrorOutput());

            $sshd->knowHost();
            foreach (['passphrase', 'none'] as $key) {
                $sshd->useKey($key);
                $refused = $this->runCommand(array_merge(['setsid', '--wait'], $target, ['echo', 'ok']));
                $this->assertNotSame(0, $refused->getExitCode(), $key);
                $this->assertStringContainsString('Permission denied (publickey', $refused->getErrorOutput(), $key);
            }
        } finally {
            $port = $sshd->port();
            $sshd->stop();
            $this->assertSame([], StandInProcess::naming('sshd_config'), 'sshd stopped');
            $this->assertSame([], StandInProcess::naming('127.0.0.1:'.$port), 'nothing left on the port');
        }
    }

    #[Test]
    public function the_http_stand_ins_answer_as_real_servers(): void
    {
        $unauthorized = HttpStandIn::unauthorized();
        $remote = $this->repos->bareRemote('http-remote');
        $smart = HttpStandIn::smartHttp($remote);
        try {
            $refused = $this->runCommand(['setsid', '--wait', 'git', 'ls-remote', $unauthorized->url()], null, ['GIT_TERMINAL_PROMPT' => '0']);
            $this->assertNotSame(0, $refused->getExitCode());
            $this->assertStringContainsString('terminal prompts disabled', $refused->getErrorOutput());
            $this->assertNotSame([], $unauthorized->requests(), 'the request was logged');

            $target = $this->repos->root().'/over-http';
            $clone = $this->runCommand(['git', 'clone', '-q', $smart->url(), $target]);
            $this->assertSame(0, $clone->getExitCode(), $clone->getErrorOutput());
            $this->assertSame($this->repos->head($remote), $this->repos->head($target), 'the clone has the served head');
        } finally {
            $ports = [$unauthorized->port(), $smart->port()];
            $unauthorized->stop();
            $smart->stop();
            foreach ($ports as $port) {
                $this->assertSame([], StandInProcess::naming('127.0.0.1:'.$port), 'the server is gone');
            }
        }
    }

    #[Test]
    public function the_silent_listener_holds_a_git_protocol_call_until_a_time_limit_ends_it(): void
    {
        $listener = SilentListener::start();
        try {
            $start = microtime(true);
            $call = $this->runCommand(['timeout', '2', 'git', 'ls-remote', $listener->gitUrl()]);
            $elapsed = microtime(true) - $start;

            $this->assertSame(124, $call->getExitCode(), 'only the time limit ended it');
            $this->assertGreaterThanOrEqual(1.9, $elapsed);
            $this->assertLessThan(4.0, $elapsed);
            $this->assertGreaterThanOrEqual(1, $listener->accepted(), 'git connected');
        } finally {
            $port = $listener->port();
            $listener->stop();
            $this->assertSame([], StandInProcess::naming('silent-listener.php '.$port), 'the listener is gone');
        }
    }

    // ------------------------------------------------------------------
    // PullJourney helpers that need no pull code.
    // ------------------------------------------------------------------

    #[Test]
    public function the_journey_helpers_give_a_private_home_and_read_the_git_log(): void
    {
        $home = $this->usePullHome($this->repos);
        $this->assertSame($home, config('project-portfolio.pull_home'));
        $this->assertSame('', file_get_contents($home.'/.gitconfig'), 'an empty .gitconfig');
        $this->assertStringStartsWith($this->repos->root().'/', $home, 'removed with the run root');

        $dir = $this->repos->builder()->repo('logged');
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true));
        $wrapper = $this->repos->gitLogging($dir);
        $this->runCommand([$wrapper, 'status', '--porcelain'], $dir, ['PP_PROBE' => 'seen']);

        $entries = $this->gitLog($dir);
        $this->assertCount(1, $entries);
        $this->assertSame('status --porcelain', $entries[0]['args']);
        $this->assertSame('seen', $entries[0]['env']['PP_PROBE'] ?? null);
    }

    // ------------------------------------------------------------------

    /** git fetch origin (plain, quiet) in $dir. */
    private function fetch(string $dir): void
    {
        $this->git($dir, ['fetch', '-q', 'origin']);
    }

    /** @return list<string> the paths the update HEAD..@{u} changes */
    private function updatePaths(string $dir): array
    {
        return array_values(array_filter(explode("\n", $this->git($dir, ['diff', '--name-only', 'HEAD', '@{u}']))));
    }

    /** Plain git (no user config, hooks off), must succeed; its trimmed output. */
    private function git(string $dir, array $args): string
    {
        $process = $this->runCommand(array_merge(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'gc.auto=0', '-c', 'maintenance.auto=false'], $args), $dir);
        $this->assertSame(0, $process->getExitCode(), 'git '.implode(' ', $args).': '.$process->getErrorOutput());

        return trim($process->getOutput());
    }

    /**
     * A plain program as a person runs it: no user or system git config,
     * and without the test process's askpass and agent variables
     * (PullRepoBuilder::WITHOUT_INHERITED).
     *
     * @param array<string, string|false> $env
     */
    private function runCommand(array $command, ?string $cwd = null, array $env = [], ?string $input = null): Process
    {
        $process = new Process($command, $cwd, $env + PullRepoBuilder::WITHOUT_INHERITED + [
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME'     => 'Test',
            'GIT_AUTHOR_EMAIL'    => 'test@example.test',
            'GIT_COMMITTER_NAME'  => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.test',
        ]);
        if ($input !== null) {
            $process->setInput($input);
        }
        $process->setTimeout(60);
        $process->run();

        return $process;
    }
}
