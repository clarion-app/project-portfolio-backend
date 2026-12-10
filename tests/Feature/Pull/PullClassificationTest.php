<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Pull\PullReasons;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\HttpStandIn;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\SilentListener;
use Tests\Support\SshServer;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Every way a pull can fail that git, ssh or the node can produce here,
 * each produced by its real failure path (real git, real ssh against a
 * real `sshd`, real http stand-ins, a closed port, an unresolvable host,
 * a silent listener, git's own ownership switch, a real permission
 * refusal) and pulled through the sweep and the queue. Each ends with its
 * code and documented sentence, backs off (one failure counted) or not,
 * is a setup reason or not, and leaves the directory as it was (beyond
 * what a fetch records, where one ran).
 *
 * Not produced here, because they need changes to the node's network
 * (routes, firewall rules): `Network is unreachable`, `No route to host`
 * and an operating-system `Connection timed out`. Nor a local-path remote
 * owned by another account: with git 2.53, `git-upload-pack` does not
 * refuse a repository under git's ownership test switch, and
 * `git http-backend` refuses it with a 500 whose text names no path.
 */
class PullClassificationTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    /** Back-off and setup, per code, as the API documents them. */
    private const FLAGS = [
        'credentials_missing' => ['backs_off' => true, 'setup' => true],
        'credentials_refused' => ['backs_off' => true, 'setup' => true],
        'unknown_host_key'    => ['backs_off' => true, 'setup' => true],
        'ssh_key_refused'     => ['backs_off' => true, 'setup' => true],
        'unreachable'         => ['backs_off' => true, 'setup' => false],
        'remote_timeout'      => ['backs_off' => true, 'setup' => false],
        'remote_not_found'    => ['backs_off' => true, 'setup' => false],
        'upstream_gone'       => ['backs_off' => false, 'setup' => false],
        'other_owner'         => ['backs_off' => false, 'setup' => true],
        'busy'                => ['backs_off' => false, 'setup' => false],
        'shallow'             => ['backs_off' => false, 'setup' => false],
        'not_writable'        => ['backs_off' => false, 'setup' => true],
        'unsupported_remote'  => ['backs_off' => false, 'setup' => true],
        'git_missing'         => ['backs_off' => false, 'setup' => true],
    ];

    private PullRepoBuilder $repos;

    /** @var list<HttpStandIn|SilentListener|SshServer> */
    private array $standIns = [];

    /** @var list<callable> run after the pull, before the assertions (restore modes) */
    private array $restore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        foreach ($this->restore as $restore) {
            $restore();
        }
        $ports = [];
        foreach ($this->standIns as $standIn) {
            $ports[] = $standIn->port();
            $standIn->stop();
        }
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        foreach ($ports as $port) {
            $this->assertSame([], StandInProcess::leftOver('127.0.0.1:'.$port), 'no process naming the stand-in\'s port is left');
            $this->assertSame([], StandInProcess::leftOver('-p '.$port), 'no ssh process naming the port is left');
        }
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string}> case => [case, code] */
    public static function cases(): array
    {
        $cases = [
            'credentials_missing: 401, no account helper'            => 'credentials_missing',
            'credentials_refused: 401 with the account helper'       => 'credentials_refused',
            'credentials_refused: 403'                               => 'credentials_refused',
            'unknown_host_key: sshd host not known'                  => 'unknown_host_key',
            'ssh_key_refused: no key sshd accepts'                   => 'ssh_key_refused',
            'unreachable: closed http port'                          => 'unreachable',
            'unreachable: closed git port'                           => 'unreachable',
            'unreachable: unresolvable host'                         => 'unreachable',
            'remote_timeout: silent listener'                        => 'remote_timeout',
            'upstream_gone: branch deleted on the remote'            => 'upstream_gone',
            'remote_not_found: a directory that is not a repository' => 'remote_not_found',
            'remote_not_found: http 404'                             => 'remote_not_found',
            'other_owner: git refuses the repository'                => 'other_owner',
            'busy: index.lock'                                       => 'busy',
            'busy: tracking ref locked during the fetch'             => 'busy',
            'shallow: shallow roots refused'                         => 'shallow',
            'not_writable: objects directory read-only at the fetch' => 'not_writable',
            'unsupported_remote: refused before git'                 => 'unsupported_remote',
            'unsupported_remote: transport refused by git'           => 'unsupported_remote',
            'git_missing: git'                                       => 'git_missing',
            'git_missing: timeout'                                   => 'git_missing',
            'git_missing: setsid'                                    => 'git_missing',
            'git_missing: ssh'                                       => 'git_missing',
        ];

        $rows = [];
        foreach ($cases as $case => $code) {
            $rows[$case] = [$case, $code];
        }

        return $rows;
    }

    #[Test]
    public function every_code_here_is_documented_with_its_flags(): void
    {
        $covered = array_unique(array_column(self::cases(), 1));
        sort($covered);
        $documented = array_keys(self::FLAGS);
        sort($documented);
        $this->assertSame($documented, $covered, 'every classified failure code has a case');
        foreach (self::FLAGS as $code => $flags) {
            $this->assertSame($flags['backs_off'], PullReasons::backsOff($code), "{$code}: back-off");
            $this->assertSame($flags['setup'], PullReasons::isSetup($code), "{$code}: setup");
        }
    }

    #[Test]
    #[DataProvider('cases')]
    public function each_failure_has_its_code_back_off_and_sentence(string $case, string $code): void
    {
        $arranged = $this->arrange($case);
        $id = $arranged['id'];
        $dir = $arranged['dir'];
        $before = PullSnapshot::take($dir);

        $at = $this->firstPull();
        foreach ($this->restore as $restore) {
            $restore();
        }
        $this->restore = [];

        $pull = $this->pullColumns($id);
        $this->assertSame($code, $pull['pull_result'], 'the result code');
        $this->assertSame(self::pullSentence($code), $pull['pull_message'], 'the documented sentence');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is cleared');
        $this->assertSame(self::FLAGS[$code]['backs_off'] ? 1 : 0, (int) $pull['pull_failures'], self::FLAGS[$code]['backs_off'] ? 'a failure that backs off' : 'no back-off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the next attempt is one interval after this one');
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertNoFailedJobs();

        if ($arranged['after'] !== null) {
            ($arranged['after'])();
        }
        if ($arranged['fetched']) {
            PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        } elseif ($arranged['snapshot']) {
            PullSnapshot::assertUnchanged($before);
        }
    }

    // ------------------------------------------------------------------

    /**
     * Build $case's repository and remote, add it and run its first check,
     * then set what the pull must meet.
     *
     * @return array{dir: string, id: string, fetched: bool, snapshot: bool, after: ?callable}
     */
    private function arrange(string $case): array
    {
        $fetched = false;
        $snapshot = true;
        $after = null;

        switch ($case) {
            case 'credentials_missing: 401, no account helper':
                [$dir, $id] = $this->cloneAt($this->stand(HttpStandIn::unauthorized())->url());
                break;

            case 'credentials_refused: 401 with the account helper':
                [$dir, $id] = $this->cloneAt($this->stand(HttpStandIn::unauthorized())->url());
                config(['project-portfolio.pull_home' => $this->repos->accountHome()]);
                break;

            case 'credentials_refused: 403':
                [$dir, $id] = $this->cloneAt($this->stand(HttpStandIn::forbidden())->url());
                break;

            case 'unknown_host_key: sshd host not known':
            case 'ssh_key_refused: no key sshd accepts':
                $sshd = SshServer::start();
                $this->standIns[] = $sshd;
                $bare = $this->repos->bareRemote('ssh-remote');
                $this->repos->pushCommits($this->repos->pusher($bare, 'ssh-pusher'));
                [$dir, $id] = $this->cloneAt($sshd->url($bare), $bare);
                config(['project-portfolio.ssh_binary' => $sshd->wrapper()]);
                if (str_starts_with($case, 'unknown_host_key')) {
                    $sshd->forgetHost();
                    $sshd->useKey('good');
                } else {
                    $sshd->knowHost();
                    $sshd->useKey('none');
                }
                break;

            case 'unreachable: closed http port':
                [$dir, $id] = $this->cloneAt('http://user:s3cr3t@127.0.0.1:'.StandInProcess::freePort().'/repo.git');
                break;

            case 'unreachable: closed git port':
                [$dir, $id] = $this->cloneAt('git://127.0.0.1:'.StandInProcess::freePort().'/repo.git');
                break;

            case 'unreachable: unresolvable host':
                [$dir, $id] = $this->cloneAt('https://user:s3cr3t@clarion-pull-test.invalid/repo.git');
                break;

            case 'remote_timeout: silent listener':
                config([
                    'project-portfolio.pull_fetch_seconds'  => 3,
                    'project-portfolio.pull_update_seconds' => 3,
                    'project-portfolio.pull_seconds'        => 10,
                    'project-portfolio.pull_claim_seconds'  => 50,
                ]);
                $listener = SilentListener::start();
                $this->standIns[] = $listener;
                [$dir, $id] = $this->cloneAt($listener->gitUrl('/repo.git'));
                break;

            case 'upstream_gone: branch deleted on the remote':
                $refusal = $this->repos->refusal('upstream_deleted');
                $dir = $refusal['dir'];
                $id = $this->addPullRepo($this->repos, $dir);
                break;

            case 'remote_not_found: a directory that is not a repository':
                $empty = $this->repos->root().'/not-a-repository';
                mkdir($empty);
                file_put_contents($empty.'/README', "not a repository\n");
                [$dir, $id] = $this->cloneAt($empty);
                break;

            case 'remote_not_found: http 404':
                [$dir, $id] = $this->cloneAt($this->stand(HttpStandIn::bundle())->url());
                break;

            case 'other_owner: git refuses the repository':
                [$dir, $id] = $this->cloneWithPushedCommit();
                $this->repos->assumeOtherOwner();
                break;

            case 'busy: index.lock':
                $refusal = $this->repos->refusal('index_lock');
                $dir = $refusal['dir'];
                $id = $this->addPullRepo($this->repos, $dir);
                break;

            case 'busy: tracking ref locked during the fetch':
                [$dir, $id] = $this->cloneWithPushedCommit();
                @mkdir($dir.'/.git/refs/remotes/origin', 0755, true);
                file_put_contents($dir.'/.git/refs/remotes/origin/main.lock', '');
                $fetched = true;
                break;

            case 'shallow: shallow roots refused':
                $refusal = $this->repos->refusal('shallow_update');
                $dir = $refusal['dir'];
                $id = $this->addPullRepo($this->repos, $dir);
                $fetched = true;
                break;

            case 'not_writable: objects directory read-only at the fetch':
                if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                    $this->markTestSkipped('running as root: mode 0555 does not stop root from writing');
                }
                $bare = $this->repos->bareRemote();
                $dir = $this->repos->clone($bare);
                $new = $this->repos->pushCommits($this->repos->pusher($bare));
                $id = $this->addPullRepo($this->repos, $dir);
                // The directory the fetched commit is written into exists
                // and is writable when the pull checks; it is made
                // read-only just as the fetch starts.
                $objects = '.git/objects/'.substr($new, 0, 2);
                if (! is_dir($dir.'/'.$objects)) {
                    mkdir($dir.'/'.$objects, 0755);
                }
                $mode = fileperms($dir.'/'.$objects) & 07777;
                $this->repos->actOn($dir, 'fetch', 'chmod', $objects, '0555');
                $this->restore[] = static function () use ($dir, $objects, $mode): void {
                    @chmod($dir.'/'.$objects, $mode);
                };
                $after = function () use ($dir, $objects): void {
                    $this->assertTrue($this->repos->actedOn($dir), 'premise: the objects directory was made read-only at the fetch');
                };
                $fetched = true;
                break;

            case 'unsupported_remote: refused before git':
                [$dir, $id] = $this->cloneAt('ftp://127.0.0.1/repo.git');
                break;

            case 'unsupported_remote: transport refused by git':
                // The address is a valid local remote when the pull reads it;
                // just as the fetch starts it becomes an `ext::` command.
                [$dir, $id] = $this->cloneWithPushedCommit();
                $config = (string) file_get_contents($dir.'/.git/config');
                $marker = $this->repos->bin('marker');
                $rewritten = (string) preg_replace('/^(\s*url\s*=\s*).*$/m', '$1ext::'.$marker.' ext-transport', $config, 1);
                $this->assertNotSame($config, $rewritten, 'premise: the remote address line was rewritten');
                $this->repos->actOn($dir, 'fetch', 'write', '.git/config', $rewritten);
                $markers = PullRepoBuilder::markerFiles();
                $this->repos->markerLogs($dir);
                $snapshot = false;
                $after = function () use ($dir, $markers, $rewritten): void {
                    $this->assertTrue($this->repos->actedOn($dir), 'premise: the address changed as the fetch started');
                    $this->assertSame($rewritten, (string) file_get_contents($dir.'/.git/config'), 'premise: the fetch met the ext:: address');
                    $this->assertSame([], PullRepoBuilder::newMarkers($markers), 'the ext:: command did not run');
                };
                break;

            case 'git_missing: git':
            case 'git_missing: timeout':
            case 'git_missing: setsid':
                [$dir, $id] = $this->cloneWithPushedCommit();
                $program = substr($case, strlen('git_missing: '));
                config(['project-portfolio.'.$program.'_binary' => $this->repos->root().'/no-such-'.$program]);
                break;

            case 'git_missing: ssh':
                $sshd = SshServer::start();
                $this->standIns[] = $sshd;
                $bare = $this->repos->bareRemote('ssh-remote');
                $this->repos->pushCommits($this->repos->pusher($bare, 'ssh-pusher'));
                [$dir, $id] = $this->cloneAt($sshd->url($bare), $bare);
                $sshd->knowHost();
                $sshd->useKey('good');
                config(['project-portfolio.ssh_binary' => $this->repos->root().'/no-such-ssh']);
                $this->repos->gitLogging($dir);
                $after = function () use ($dir, $sshd): void {
                    $this->assertNotContains('fetch', $this->gitSubcommands($dir), 'nothing was fetched');
                    $this->assertStringNotContainsString('git-upload-pack', $sshd->log(), 'sshd was never asked');
                };
                break;

            default:
                $this->fail("unknown case {$case}");
        }

        return ['dir' => $dir, 'id' => $id, 'fetched' => $fetched, 'snapshot' => $snapshot, 'after' => $after];
    }

    /**
     * A clone of a fresh bare remote (or $bare) whose `origin` points at
     * $address, added and checked.
     *
     * @return array{0: string, 1: string}
     */
    private function cloneAt(string $address, ?string $bare = null): array
    {
        $bare ??= $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->remoteAddress($dir, $address);

        return [$dir, $this->addPullRepo($this->repos, $dir)];
    }

    /** $standIn, stopped in tearDown. */
    private function stand(HttpStandIn $standIn): HttpStandIn
    {
        $this->standIns[] = $standIn;

        return $standIn;
    }

    /** @return array{0: string, 1: string} a clone of a local bare remote with one commit waiting */
    private function cloneWithPushedCommit(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($this->repos->pusher($bare));

        return [$dir, $this->addPullRepo($this->repos, $dir)];
    }
}
