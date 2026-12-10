<?php

namespace Tests\Unit\Git;

use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use ClarionApp\ProjectPortfolio\Git\PullCommand;
use ClarionApp\ProjectPortfolio\Git\PullRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PullRepoBuilder;
use Tests\TestCase;

/**
 * `PullRunner` starts only the named `PullCommand` shapes, each as
 * `setsid --wait timeout --kill-after=5 <s> git --no-pager --git-dir=…
 * --work-tree=… -c … <subcommand> <args>`, in the project directory, with
 * a replaced environment and empty standard input.
 *
 * The shapes are observed through the logging wrappers (`timeout-logging`
 * as `timeout_binary`, `git-logging` as `git_binary`, the real `setsid`),
 * which log what the real `timeout` and the real git were started with
 * and then run them, against a real clone of a real bare remote.
 *
 * - Anything a named constructor did not build (rebase, reset, checkout,
 *   switch, stash, commit, clean, push, submodule, update-ref, gc, and a
 *   fetch or merge built by hand) is refused before any process starts.
 * - Ref names, remote names and object ids are validated when the
 *   command is built.
 * - The fetch and the merge carry exactly their arguments and every
 *   override of a program or transport setting; never `-c credential.*`
 *   and never `safe.directory`.
 * - The account's credential helpers travel only in `GIT_CONFIG_COUNT`
 *   pairs after an empty `credential.helper`, so a helper value is never
 *   in any process's arguments.
 * - The environment holds exactly the listed values: nothing else of the
 *   worker's own (its desktop session, terminal, git or askpass
 *   variables), its absolute PATH entries only, its proxy variables, and
 *   its ssh agent only when the node allows it.
 * - Symfony's own timeout is `<s> + 8`, after `timeout`'s KILL at
 *   `<s> + 5`.
 */
class PullCommandsAllowlistTest extends TestCase
{
    private const OID40 = '0123456789abcdef0123456789abcdef01234567';

    private const OID64 = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const HELPER = '!f() { echo token='.PullRepoBuilder::ACCOUNT_SECRET.'; }; f';

    private const SSH_OPTIONS = '-o BatchMode=yes -o StrictHostKeyChecking=yes -o UpdateHostKeys=no'
        .' -o PasswordAuthentication=no -o KbdInteractiveAuthentication=no'
        .' -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=2'
        .' -o ClearAllForwardings=yes -o PermitLocalCommand=no -o RequestTTY=no';

    /** Every override of a program-naming or transport setting each pull process carries. */
    private const COMMON_OVERRIDES = [
        'core.hooksPath=/dev/null',
        'core.fsmonitor=false',
        'core.alternateRefsCommand=',
        'core.sshCommand=',
        'core.askPass=',
        'transfer.bundleURI=false',
        'http.sslVerify=true',
        'merge.verifySignatures=false',
        'merge.autoStash=false',
        'diff.external=',
        'gc.auto=0',
        'maintenance.auto=false',
        'submodule.recurse=false',
        'fetch.recurseSubmodules=false',
    ];

    private const FETCH_ARGS = [
        'fetch', '--porcelain', '--verbose', '--no-tags', '--refmap=', '--no-prune', '--no-prune-tags',
        '--no-recurse-submodules', '--no-write-fetch-head', '--no-auto-gc', '--no-auto-maintenance',
        '--no-write-commit-graph', '--upload-pack=git-upload-pack',
        'origin', '+refs/heads/main:refs/remotes/origin/main',
    ];

    private const MERGE_FLAGS = [
        'merge', '--ff-only', '--no-verify', '--no-edit', '--no-stat', '--no-log', '--no-autostash',
        '--no-verify-signatures', '--no-overwrite-ignore', '--quiet',
    ];

    private const PROXY_VARIABLES = ['http_proxy', 'https_proxy', 'HTTPS_PROXY', 'no_proxy', 'NO_PROXY', 'all_proxy', 'ALL_PROXY'];

    private PullRepoBuilder $builder;

    private string $dir;

    private string $pusher;

    private string $home;

    private float $startedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startedAt = microtime(true);
        $this->builder = new PullRepoBuilder();
        $remote = $this->builder->bareRemote();
        $this->dir = $this->builder->clone($remote);
        $this->pusher = $this->builder->pusher($remote);
        $this->allowRoots($this->builder->root());

        $this->home = $this->builder->root().'/account-home';
        mkdir($this->home, 0700, true);
        file_put_contents($this->home.'/.gitconfig', implode("\n", [
            '[credential]',
            "\thelper = \"!f() { echo token=".PullRepoBuilder::ACCOUNT_SECRET."; }; f\"",
            '[credential "https://scoped.example"]',
            "\thelper = scoped-helper",
            '',
        ]));

        config([
            'project-portfolio.pull_home'                   => $this->home,
            'project-portfolio.setsid_binary'               => 'setsid',
            'project-portfolio.ssh_binary'                  => 'ssh',
            'project-portfolio.pull_fetch_seconds'          => 40,
            'project-portfolio.pull_update_seconds'         => 15,
            'project-portfolio.pull_seconds'                => 55,
            'project-portfolio.git_timeout_seconds'         => 10,
            'project-portfolio.pull_use_ssh_agent'          => false,
            'project-portfolio.pull_ssh_auth_sock_override' => null,
        ]);
        $this->builder->gitLogging($this->dir);
        $this->builder->timeoutLogging($this->dir);
    }

    protected function tearDown(): void
    {
        // The account helper read may run the logging wrapper in a working
        // directory of its own; remove the logs it wrote for this home.
        foreach (glob('/tmp/pp-git-logging-*.log') ?: [] as $log) {
            if (filemtime($log) >= (int) $this->startedAt - 1 && str_contains((string) @file_get_contents($log), $this->home)) {
                @unlink($log);
            }
        }
        $this->builder->cleanup();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Refused before any process starts.
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function refusedShapes(): array
    {
        return [
            'rebase'           => ['rebase', ['origin/main']],
            'reset'            => ['reset', ['--hard', 'origin/main']],
            'checkout'         => ['checkout', ['main']],
            'switch'           => ['switch', ['main']],
            'stash'            => ['stash', ['push']],
            'commit'           => ['commit', ['-m', 'x']],
            'clean'            => ['clean', ['-fdx']],
            'push'             => ['push', ['origin', 'main']],
            'submodule'        => ['submodule', ['update', '--init']],
            'update-ref'       => ['update-ref', ['refs/heads/main', self::OID40]],
            'gc'               => ['gc', []],
            'a fetch by hand'  => ['fetch', ['origin']],
            'a merge by hand'  => ['merge', ['--ff-only', self::OID40]],
            'a pull'           => ['pull', ['--ff-only']],
        ];
    }

    /** @param list<string> $args */
    #[DataProvider('refusedShapes')]
    #[Test]
    public function a_shape_no_named_constructor_built_is_refused_before_a_process_starts(string $subcommand, array $args): void
    {
        $runner = new PullRunner();

        try {
            $runner->run(PullCommand::raw($subcommand, $args), $this->dir, $this->repo());
            $this->fail("{$subcommand} is not a pull shape and must be refused");
        } catch (GitFailure $e) {
            $this->assertSame('git_unsafe_command', $e->code());
        }

        $this->assertSame([], $this->gitEntries(), "no git process started for {$subcommand}");
        $this->assertSame([], $this->builder->timeoutLog($this->dir), "no timeout process started for {$subcommand}");
    }

    // ------------------------------------------------------------------
    // Validated when the command is built.
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> remote ref, tracking ref */
    public static function badRefs(): array
    {
        return [
            'remote ref with ..'               => ['refs/heads/a..b', 'refs/remotes/origin/main'],
            'tracking ref with ..'             => ['refs/heads/main', 'refs/remotes/origin/a..b'],
            'control character'                => ["refs/heads/ma\x01in", 'refs/remotes/origin/main'],
            'DEL'                              => ["refs/heads/ma\x7Fin", 'refs/remotes/origin/main'],
            'tilde'                            => ['refs/heads/main~1', 'refs/remotes/origin/main'],
            'caret'                            => ['refs/heads/main^', 'refs/remotes/origin/main'],
            'colon'                            => ['refs/heads/a:b', 'refs/remotes/origin/main'],
            'question mark'                    => ['refs/heads/a?', 'refs/remotes/origin/main'],
            'star'                             => ['refs/heads/*', 'refs/remotes/origin/main'],
            'bracket'                          => ['refs/heads/a[b', 'refs/remotes/origin/main'],
            'backslash'                        => ['refs/heads/a\\b', 'refs/remotes/origin/main'],
            'space'                            => ['refs/heads/a b', 'refs/remotes/origin/main'],
            'leading dash'                     => ['-refs/heads/main', 'refs/remotes/origin/main'],
            'option as tracking ref'           => ['refs/heads/main', '--upload-pack=evil'],
            'trailing .lock'                   => ['refs/heads/main.lock', 'refs/remotes/origin/main'],
            'tracking trailing .lock'          => ['refs/heads/main', 'refs/remotes/origin/main.lock'],
            'longer than 255 bytes'            => ['refs/heads/'.str_repeat('a', 245), 'refs/remotes/origin/main'],
            'tracking ref not a remote ref'    => ['refs/heads/main', 'refs/heads/main'],
            'tracking ref under tags'          => ['refs/heads/main', 'refs/tags/v1'],
            'remote ref not a branch'          => ['refs/tags/v1', 'refs/remotes/origin/main'],
            'remote ref short name'            => ['main', 'refs/remotes/origin/main'],
            'empty remote ref'                 => ['', 'refs/remotes/origin/main'],
        ];
    }

    #[DataProvider('badRefs')]
    #[Test]
    public function a_bad_ref_name_is_refused_when_the_fetch_is_built(string $remoteRef, string $trackingRef): void
    {
        $this->assertUnsafeCommand(fn () => PullCommand::fetch('origin', $remoteRef, $trackingRef));
    }

    /** @return array<string, array{0: string}> */
    public static function badRemoteNames(): array
    {
        return [
            'empty'                 => [''],
            'leading dash'          => ['-origin'],
            'option'                => ['--upload-pack=evil'],
            'leading dot'           => ['.origin'],
            'leading underscore'    => ['_origin'],
            'two dots'              => ['up..stream'],
            'space'                 => ['up stream'],
            'colon'                 => ['up:stream'],
            'at sign'               => ['user@host'],
            'newline'               => ["origin\nx"],
            'longer than 100'       => [str_repeat('a', 101)],
        ];
    }

    #[DataProvider('badRemoteNames')]
    #[Test]
    public function a_bad_remote_name_is_refused_when_the_command_is_built(string $remote): void
    {
        $this->assertUnsafeCommand(fn () => PullCommand::fetch($remote, 'refs/heads/main', 'refs/remotes/origin/main'), 'fetch');
        $this->assertUnsafeCommand(fn () => PullCommand::getUrl($remote), 'ls-remote --get-url');
    }

    /** @return array<string, array{0: string}> */
    public static function badOids(): array
    {
        return [
            'short'             => ['0123456789abcdef'],
            'uppercase'         => [strtoupper(self::OID40)],
            '41 digits'         => [self::OID40.'0'],
            '63 digits'         => [substr(self::OID64, 1)],
            'not hex'           => ['g123456789abcdef0123456789abcdef01234567'],
            'a ref'             => ['refs/remotes/origin/main'],
            'HEAD'              => ['HEAD'],
            'an option'         => ['--upload-pack=evil'],
            'a range'           => [self::OID40.'..'.self::OID40],
            'trailing newline'  => [self::OID40."\n"],
            'empty'             => [''],
        ];
    }

    #[DataProvider('badOids')]
    #[Test]
    public function a_bad_object_id_is_refused_when_the_command_is_built(string $oid): void
    {
        $this->assertUnsafeCommand(fn () => PullCommand::merge($oid), 'merge');
        $this->assertUnsafeCommand(fn () => PullCommand::aheadBehind($oid, self::OID40), 'ahead/behind, first');
        $this->assertUnsafeCommand(fn () => PullCommand::aheadBehind(self::OID40, $oid), 'ahead/behind, second');
    }

    /** @return array<string, array{0: string}> */
    public static function badBranchRefs(): array
    {
        return [
            'two dots'            => ['refs/heads/a..b'],
            'control character'   => ["refs/heads/ma\x01in"],
            'tilde'               => ['refs/heads/main~1'],
            'colon'               => ['refs/heads/a:b'],
            'space'               => ['refs/heads/a b'],
            'leading dash'        => ['-refs/heads/main'],
            'trailing .lock'      => ['refs/heads/main.lock'],
            'longer than 255'     => ['refs/heads/'.str_repeat('a', 245)],
            'not a branch'        => ['refs/remotes/origin/main'],
            'short name'          => ['main'],
            'an option'           => ['--format=%(objectname)'],
        ];
    }

    #[DataProvider('badBranchRefs')]
    #[Test]
    public function a_bad_branch_ref_is_refused_when_the_upstream_read_is_built(string $ref): void
    {
        $this->assertUnsafeCommand(fn () => PullCommand::upstream($ref));
    }

    #[Test]
    public function valid_values_build_without_complaint(): void
    {
        $this->assertInstanceOf(PullCommand::class, PullCommand::fetch('origin', 'refs/heads/main', 'refs/remotes/origin/main'));
        $this->assertInstanceOf(PullCommand::class, PullCommand::fetch('up.stream/x_1-a', 'refs/heads/feature/x-1.2', 'refs/remotes/up.stream/x_1-a/feature/x-1.2'));
        $this->assertInstanceOf(PullCommand::class, PullCommand::fetch(str_repeat('a', 100), 'refs/heads/main', 'refs/remotes/a/main'));
        $this->assertInstanceOf(PullCommand::class, PullCommand::getUrl('origin'));
        $this->assertInstanceOf(PullCommand::class, PullCommand::upstream('refs/heads/main'));
        $this->assertInstanceOf(PullCommand::class, PullCommand::merge(self::OID40));
        $this->assertInstanceOf(PullCommand::class, PullCommand::merge(self::OID64));
        $this->assertInstanceOf(PullCommand::class, PullCommand::aheadBehind(self::OID40, self::OID40));
    }

    // ------------------------------------------------------------------
    // The started processes.
    // ------------------------------------------------------------------

    #[Test]
    public function the_fetch_starts_with_exactly_its_prefix_overrides_and_arguments(): void
    {
        $new = $this->builder->pushCommits($this->pusher, 2);
        // `git clone` itself creates the symref origin/HEAD; remove it so the
        // assertion below sees whether the fetch creates one.
        $this->assertTrue($this->builder->plainGit($this->dir, ['update-ref', '-d', '--no-deref', 'refs/remotes/origin/HEAD'])->isSuccessful());
        $this->assertNull($this->builder->rev($this->dir, 'refs/remotes/origin/HEAD'), 'premise: no origin/HEAD before the fetch');

        $result = (new PullRunner())->run(
            PullCommand::fetch('origin', 'refs/heads/main', 'refs/remotes/origin/main'),
            $this->dir,
            $this->repo(),
        );

        $this->assertSame(0, $result['exit'], 'the fetch ran: '.$result['error']);
        $this->assertSame($new, $this->builder->rev($this->dir, 'refs/remotes/origin/main'), 'the tracking ref moved to the pushed commit');
        $this->assertNull($this->builder->rev($this->dir, 'refs/remotes/origin/HEAD'), 'no origin/HEAD was created');

        $entry = $this->gitEntry('fetch');
        [$overrides, $rest] = $this->splitGitArgs($entry['args']);
        $this->assertSame(self::FETCH_ARGS, $rest, 'exactly the fetch arguments');
        $this->assertOverrides($overrides, array_merge(self::COMMON_OVERRIDES, ['remote.origin.followRemoteHEAD=never']));
        $this->assertTimeoutLine('fetch', 40.0, $entry['args']);
    }

    #[Test]
    public function the_merge_starts_with_exactly_its_prefix_overrides_and_arguments(): void
    {
        $new = $this->builder->pushCommits($this->pusher, 2);
        $runner = new PullRunner();
        $runner->run(PullCommand::fetch('origin', 'refs/heads/main', 'refs/remotes/origin/main'), $this->dir, $this->repo());
        $this->assertSame($new, $this->builder->rev($this->dir, 'refs/remotes/origin/main'), 'premise: fetched');

        $result = $runner->run(PullCommand::merge($new), $this->dir, $this->repo());

        $this->assertSame(0, $result['exit'], 'the merge ran: '.$result['error']);
        $this->assertSame($new, $this->builder->head($this->dir), 'the branch fast-forwarded');

        $entry = $this->gitEntry('merge');
        [$overrides, $rest] = $this->splitGitArgs($entry['args']);
        $this->assertSame(array_merge(self::MERGE_FLAGS, [$new]), $rest, 'exactly the merge arguments');
        $this->assertOverrides($overrides, self::COMMON_OVERRIDES);
        $this->assertTimeoutLine('merge', 15.0, $entry['args']);
    }

    #[Test]
    public function a_read_only_shape_carries_the_same_prefix_and_the_local_read_limit(): void
    {
        $result = (new PullRunner())->run(PullCommand::symbolicRef(), $this->dir, $this->repo());

        $this->assertSame(0, $result['exit']);
        $this->assertSame('refs/heads/main', trim($result['output']));

        $entry = $this->gitEntry('symbolic-ref');
        [$overrides, $rest] = $this->splitGitArgs($entry['args']);
        $this->assertSame(['symbolic-ref', '-q', 'HEAD'], $rest);
        $this->assertOverrides($overrides, self::COMMON_OVERRIDES);
        $this->assertTimeoutLine('symbolic-ref', 10.0, $entry['args']);
    }

    #[Test]
    public function the_environment_of_the_fetch_and_the_merge_is_exactly_the_listed_one(): void
    {
        $new = $this->builder->pushCommits($this->pusher, 1);
        $runner = new PullRunner();
        $runner->run(PullCommand::fetch('origin', 'refs/heads/main', 'refs/remotes/origin/main'), $this->dir, $this->repo());
        $runner->run(PullCommand::merge($new), $this->dir, $this->repo());
        $this->assertSame($new, $this->builder->head($this->dir), 'premise: both ran');

        foreach (['fetch', 'merge'] as $subcommand) {
            $env = $this->gitEntry($subcommand)['env'];
            unset($env['GIT_OPTIONAL_LOCKS']);
            $this->assertSame($this->expectedEnv(), $this->comparable($env), "{$subcommand}: exactly the listed environment");
        }
    }

    #[Test]
    public function a_read_only_shape_also_takes_no_optional_locks(): void
    {
        (new PullRunner())->run(PullCommand::symbolicRef(), $this->dir, $this->repo());

        $env = $this->gitEntry('symbolic-ref')['env'];
        $this->assertSame('0', $env['GIT_OPTIONAL_LOCKS'] ?? null, 'a read-only shape takes no optional locks');
        unset($env['GIT_OPTIONAL_LOCKS']);
        $this->assertSame($this->expectedEnv(), $this->comparable($env), 'otherwise exactly the listed environment');
    }

    #[Test]
    public function the_worker_variables_that_must_not_reach_git_are_absent(): void
    {
        (new PullRunner())->run(PullCommand::symbolicRef(), $this->dir, $this->repo());

        $env = $this->gitEntry('symbolic-ref')['env'];
        foreach (['DISPLAY', 'WAYLAND_DISPLAY', 'TERM', 'GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_EDITOR',
            'DBUS_SESSION_BUS_ADDRESS', 'XDG_RUNTIME_DIR', 'GIT_CONFIG_PARAMETERS', 'GIT_TRACE', 'LANG', 'USER', 'SHELL'] as $name) {
            $this->assertArrayNotHasKey($name, $env, "{$name} from the worker never reaches git");
        }
        foreach (array_keys($env) as $name) {
            if (str_starts_with($name, 'GIT_CONFIG')) {
                $this->assertContains($name, array_keys($this->expectedEnv()), "{$name} is only one of the pull's own");
            }
        }
        $this->assertSame('', $env['GIT_ASKPASS'] ?? null, "the worker's own askpass (Composer exports one) is replaced by an empty value");
    }

    #[Test]
    public function the_account_helpers_travel_only_in_the_environment(): void
    {
        $new = $this->builder->pushCommits($this->pusher, 1);
        $runner = new PullRunner();
        $runner->run(PullCommand::symbolicRef(), $this->dir, $this->repo());
        $runner->run(PullCommand::fetch('origin', 'refs/heads/main', 'refs/remotes/origin/main'), $this->dir, $this->repo());
        $runner->run(PullCommand::merge($new), $this->dir, $this->repo());

        $entries = $this->gitEntries();
        $this->assertCount(3, $entries, 'premise: three pull processes ran');
        foreach ($entries as $entry) {
            $this->assertStringNotContainsString(PullRepoBuilder::ACCOUNT_SECRET, $entry['args'], 'no helper value in git argv');
            $this->assertStringNotContainsString('scoped-helper', $entry['args'], 'no helper value in git argv');
            [$overrides] = $this->splitGitArgs($entry['args']);
            foreach ($overrides as $override) {
                $this->assertStringStartsNotWith('credential.', $override, 'no -c credential.*');
                $this->assertStringStartsNotWith('safe.directory', $override, 'no safe.directory');
            }
            $this->assertSame('3', $entry['env']['GIT_CONFIG_COUNT'] ?? null);
            $this->assertSame('credential.helper', $entry['env']['GIT_CONFIG_KEY_0'] ?? null, 'pair 0 empties the helper list');
            $this->assertSame('', $entry['env']['GIT_CONFIG_VALUE_0'] ?? null);
            $this->assertSame('credential.helper', $entry['env']['GIT_CONFIG_KEY_1'] ?? null, "then the account's helpers, in order");
            $this->assertSame(self::HELPER, $entry['env']['GIT_CONFIG_VALUE_1'] ?? null);
            $this->assertSame('credential.https://scoped.example.helper', $entry['env']['GIT_CONFIG_KEY_2'] ?? null);
            $this->assertSame('scoped-helper', $entry['env']['GIT_CONFIG_VALUE_2'] ?? null);
        }

        $timeoutLines = $this->builder->timeoutLog($this->dir);
        $this->assertCount(3, $timeoutLines, 'premise: three timeout processes ran');
        foreach ($timeoutLines as $line) {
            $this->assertStringNotContainsString(PullRepoBuilder::ACCOUNT_SECRET, $line, 'no helper value in timeout argv');
            $this->assertStringNotContainsString('scoped-helper', $line, 'no helper value in timeout argv');
        }
    }

    #[Test]
    public function without_the_ssh_agent_setting_no_agent_socket_reaches_git(): void
    {
        config(['project-portfolio.pull_use_ssh_agent' => false]);

        (new PullRunner())->run(PullCommand::symbolicRef(), $this->dir, $this->repo());

        $this->assertArrayNotHasKey(
            'SSH_AUTH_SOCK',
            $this->gitEntry('symbolic-ref')['env'],
            'pulling without the agent removes the worker\'s socket'.(getenv('SSH_AUTH_SOCK') === false ? ' (this test process has none)' : ' (this test process has one)')
        );
    }

    #[Test]
    public function with_the_ssh_agent_setting_the_agent_socket_reaches_git(): void
    {
        $socket = $this->builder->root().'/agent/agent.sock';
        config([
            'project-portfolio.pull_use_ssh_agent'          => true,
            'project-portfolio.pull_ssh_auth_sock_override' => $socket,
        ]);

        (new PullRunner())->run(PullCommand::symbolicRef(), $this->dir, $this->repo());

        $env = $this->gitEntry('symbolic-ref')['env'];
        $this->assertSame($socket, $env['SSH_AUTH_SOCK'] ?? null, 'the agent socket is passed through');
        unset($env['SSH_AUTH_SOCK'], $env['GIT_OPTIONAL_LOCKS']);
        $this->assertSame($this->expectedEnv(), $this->comparable($env), 'and nothing else changes');
    }

    // ------------------------------------------------------------------
    // The process object: setsid outermost, Symfony's backstop, stdin.
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: float}> */
    public static function shapesAndLimits(): array
    {
        return [
            'fetch'        => ['fetch', 40.0],
            'merge'        => ['merge', 15.0],
            'symbolic-ref' => ['symbolic-ref', 10.0],
        ];
    }

    #[DataProvider('shapesAndLimits')]
    #[Test]
    public function each_process_is_setsid_then_timeout_with_symfony_eight_seconds_later_and_empty_input(string $shape, float $limit): void
    {
        $process = (new PullRunner())->processFor($this->command($shape), $this->dir, $this->repo());

        $setsid = GitRunner::resolveBinary('setsid', (string) getenv('PATH'));
        $this->assertNotNull($setsid, 'premise: setsid is installed');
        $line = $process->getCommandLine();
        $this->assertStringStartsWith(
            "'{$setsid}' '--wait' '".$this->builder->bin('timeout-logging')."' '--kill-after=5' ",
            $line,
            'setsid is outermost, then timeout with a kill five seconds after its signal'
        );
        $seconds = $this->secondsIn($line);
        $this->assertEqualsWithDelta($limit, $seconds, 0.001, "{$shape}: its own limit");
        $this->assertEqualsWithDelta($seconds + 8, (float) $process->getTimeout(), 0.001, "{$shape}: Symfony's backstop is the limit + 8");
        $this->assertSame('', $process->getInput(), "{$shape}: empty standard input");
        $this->assertSame($this->dir, $process->getWorkingDirectory(), "{$shape}: started in the project directory");
    }

    #[Test]
    public function a_near_deadline_shortens_the_limit_and_the_backstop_with_it(): void
    {
        $runner = new PullRunner(microtime(true) + 20.0);

        $fetch = $runner->processFor($this->command('fetch'), $this->dir, $this->repo());
        $seconds = $this->secondsIn($fetch->getCommandLine());
        $this->assertLessThanOrEqual(20.0, $seconds, 'the fetch gets no more than the time left');
        $this->assertGreaterThan(18.0, $seconds, 'and about all of it');
        $this->assertEqualsWithDelta($seconds + 8, (float) $fetch->getTimeout(), 0.001);

        $merge = $runner->processFor($this->command('merge'), $this->dir, $this->repo());
        $this->assertEqualsWithDelta(15.0, $this->secondsIn($merge->getCommandLine()), 0.001, 'the merge keeps its own shorter limit');
    }

    // ------------------------------------------------------------------

    private function repo(): GitRepository
    {
        return new GitRepository($this->dir, $this->dir.'/.git', $this->dir.'/.git');
    }

    private function command(string $shape): PullCommand
    {
        return match ($shape) {
            'fetch'        => PullCommand::fetch('origin', 'refs/heads/main', 'refs/remotes/origin/main'),
            'merge'        => PullCommand::merge($this->builder->head($this->dir)),
            'symbolic-ref' => PullCommand::symbolicRef(),
        };
    }

    private function assertUnsafeCommand(callable $build, string $what = 'the command'): void
    {
        try {
            $build();
        } catch (GitFailure $e) {
            $this->assertSame('git_unsafe_command', $e->code(), "{$what}: refused as an unsafe command");

            return;
        }
        $this->fail("{$what}: the bad value must be refused when the command is built");
    }

    /**
     * Split git's logged arguments: the fixed prefix (checked here), the
     * `-c` values, and the subcommand with its arguments.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function splitGitArgs(string $args): array
    {
        $tokens = explode(' ', $args);
        $this->assertSame(
            ['--no-pager', '--git-dir='.$this->dir.'/.git', '--work-tree='.$this->dir],
            array_slice($tokens, 0, 3),
            'git --no-pager --git-dir=… --work-tree=… first'
        );
        $overrides = [];
        $i = 3;
        while (($tokens[$i] ?? null) === '-c') {
            $overrides[] = $tokens[$i + 1] ?? '';
            $i += 2;
        }

        return [$overrides, array_slice($tokens, $i)];
    }

    /** @param list<string> $expected */
    private function assertOverrides(array $overrides, array $expected): void
    {
        foreach ($expected as $override) {
            $this->assertContains($override, $overrides, "-c {$override}");
        }
        foreach ($overrides as $override) {
            $this->assertStringStartsNotWith('credential.', $override, 'no -c credential.*');
            $this->assertStringStartsNotWith('safe.directory', $override, 'no safe.directory: git\'s ownership check stands');
            $this->assertStringStartsNotWith('protocol.allow=never', $override, 'the pull may use the network');
        }
    }

    /** The timeout-logging line of $subcommand: `--kill-after=5 <s> <git> <git's own arguments>`. */
    private function assertTimeoutLine(string $subcommand, float $limit, string $gitArgs): void
    {
        $found = null;
        foreach ($this->builder->timeoutLog($this->dir) as $line) {
            if (str_contains($line, ' '.$subcommand.' ')) {
                $found = $line;
            }
        }
        $this->assertNotNull($found, "timeout-logging logged the {$subcommand} process");
        $args = substr($found, (int) strpos($found, 'args: ') + strlen('args: '));
        $tokens = explode(' ', $args);
        $this->assertSame('--kill-after=5', $tokens[0], 'timeout kills five seconds after its signal');
        $this->assertTrue(is_numeric($tokens[1]), 'timeout gets its limit');
        $this->assertEqualsWithDelta($limit, (float) $tokens[1], 0.001, "{$subcommand}: its own limit");
        $this->assertSame((string) config('project-portfolio.git_binary'), $tokens[2], 'timeout starts the resolved git');
        $this->assertSame($gitArgs, implode(' ', array_slice($tokens, 3)), 'and git gets exactly the logged arguments');
    }

    private function secondsIn(string $commandLine): float
    {
        $this->assertSame(1, preg_match("/'--kill-after=5' '([0-9]+(?:\\.[0-9]+)?)'/", $commandLine, $m), 'the limit follows --kill-after=5');

        return (float) $m[1];
    }

    /** @return array<string, string> the environment every pull process gets (GIT_OPTIONAL_LOCKS aside) */
    private function expectedEnv(): array
    {
        $ssh = GitRunner::resolveBinary('ssh', (string) getenv('PATH'));
        $this->assertNotNull($ssh, 'premise: ssh is installed');
        $path = implode(PATH_SEPARATOR, array_values(array_filter(
            explode(PATH_SEPARATOR, (string) getenv('PATH')),
            static fn (string $dir): bool => str_starts_with($dir, '/'),
        )));

        $env = [
            'PATH'                     => $path,
            'HOME'                     => $this->home,
            'XDG_CONFIG_HOME'          => $this->home.'/.config',
            'GIT_CONFIG_GLOBAL'        => '/dev/null',
            'GIT_CONFIG_NOSYSTEM'      => '1',
            'GIT_CONFIG_COUNT'         => '3',
            'GIT_CONFIG_KEY_0'         => 'credential.helper',
            'GIT_CONFIG_VALUE_0'       => '',
            'GIT_CONFIG_KEY_1'         => 'credential.helper',
            'GIT_CONFIG_VALUE_1'       => self::HELPER,
            'GIT_CONFIG_KEY_2'         => 'credential.https://scoped.example.helper',
            'GIT_CONFIG_VALUE_2'       => 'scoped-helper',
            'GIT_TERMINAL_PROMPT'      => '0',
            'GIT_ASKPASS'              => '',
            'SSH_ASKPASS'              => '',
            'SSH_ASKPASS_REQUIRE'      => 'never',
            'GIT_PROXY_COMMAND'        => '',
            'GIT_ALLOW_PROTOCOL'       => 'https:http:ssh:git:file',
            'GIT_NO_LAZY_FETCH'        => '1',
            'GIT_NO_REPLACE_OBJECTS'   => '1',
            'GIT_SSH_VARIANT'          => 'ssh',
            'GIT_SSH_COMMAND'          => escapeshellarg($ssh).' '.self::SSH_OPTIONS,
            'GIT_PAGER'                => 'cat',
            'GIT_HTTP_LOW_SPEED_LIMIT' => '1000',
            'GIT_HTTP_LOW_SPEED_TIME'  => '20',
            'LC_ALL'                   => 'C',
        ];
        foreach (self::PROXY_VARIABLES as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $env[$name] = $value;
            }
        }
        ksort($env);

        return $env;
    }

    /**
     * The logged environment without what the logging shell adds itself
     * (`PWD`), sorted.
     *
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private function comparable(array $env): array
    {
        unset($env['PWD']);
        ksort($env);

        return $env;
    }

    /** @return array{args: string, env: array<string, string>} the last git-logging entry whose subcommand is $subcommand */
    private function gitEntry(string $subcommand): array
    {
        $found = null;
        foreach ($this->gitEntries() as $entry) {
            if (in_array($subcommand, $this->splitGitArgsLoose($entry['args']), true)) {
                $found = $entry;
            }
        }
        $this->assertNotNull($found, "git-logging logged a {$subcommand} process");

        return $found;
    }

    /** @return list<string> the subcommand position of a logged argument line, without asserting the prefix */
    private function splitGitArgsLoose(string $args): array
    {
        $tokens = explode(' ', $args);
        $i = 0;
        while ($i < count($tokens) && ($tokens[$i] === '-c' || str_starts_with($tokens[$i], '--'))) {
            $i += $tokens[$i] === '-c' ? 2 : 1;
        }

        return [$tokens[$i] ?? ''];
    }

    /** @return list<array{args: string, env: array<string, string>}> */
    private function gitEntries(): array
    {
        $log = $this->builder->gitLoggingLog($this->dir);
        if (!is_file($log)) {
            return [];
        }
        $entries = [];
        $current = null;
        foreach (explode("\n", (string) file_get_contents($log)) as $line) {
            if (str_starts_with($line, 'args: ')) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = ['args' => substr($line, 6), 'env' => []];
                continue;
            }
            if ($current !== null && str_contains($line, '=')) {
                $current['env'][substr($line, 0, (int) strpos($line, '='))] = substr($line, (int) strpos($line, '=') + 1);
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }
}
