<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\SshServer;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * An ssh remote served by a real, unprivileged `sshd`, reached with the
 * real `ssh` through a client configuration of the test's own (its
 * known-hosts file, one key, no agent): an unknown host key is never
 * accepted or recorded, a key that needs a passphrase and a missing key are
 * refused without a prompt, and a known host with a key that needs none is
 * pulled. The repository's own `core.sshCommand` (live under plain git) is
 * never used.
 */
class NoPromptSshTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    private ?SshServer $sshd = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        $port = $this->sshd?->port();
        Carbon::setTestNow();
        $this->sshd?->stop();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        if ($port !== null) {
            $this->assertSame([], StandInProcess::leftOver('127.0.0.1:'.$port), 'no ssh process naming the port is left');
            $this->assertSame([], StandInProcess::leftOver('-p '.$port), 'no ssh process naming the port is left');
        }
        parent::tearDown();
    }

    /**
     * case => [whether the host is known, the key offered, the result code].
     *
     * @return array<string, array{0: bool, 1: string, 2: string}>
     */
    public static function cases(): array
    {
        return [
            'unknown host key'           => [false, 'good', 'unknown_host_key'],
            'passphrase key and no agent' => [true, 'passphrase', 'ssh_key_refused'],
            'no key'                     => [true, 'none', 'ssh_key_refused'],
            'known host and a good key'  => [true, 'good', 'pulled'],
        ];
    }

    #[Test]
    #[DataProvider('cases')]
    public function an_ssh_remote_never_prompts_and_never_accepts_a_host_key(bool $known, string $key, string $code): void
    {
        $control = $this->repos->hostileControl('core.sshCommand');
        $this->assertTrue($control['live'], "premise: plain git runs the repository's core.sshCommand");

        $this->sshd = SshServer::start();
        $bare = $this->repos->bareRemote('ssh-remote');
        $pusher = $this->repos->pusher($bare, 'ssh-pusher');
        $dir = $this->repos->clone($bare, 'ssh-clone');
        $this->repos->remoteAddress($dir, $this->sshd->url($bare));
        $this->assertSame(0, $this->repos->plainGit($dir, ['config', 'core.sshCommand', $this->repos->bin('marker')])->getExitCode());
        $this->assertSame(0, $this->repos->plainGit($dir, ['config', 'ssh.variant', 'ssh'])->getExitCode());
        $new = $this->repos->pushCommits($pusher);
        $id = $this->addPullRepo($this->repos, $dir);

        config(['project-portfolio.ssh_binary' => $this->sshd->wrapper()]);
        $known ? $this->sshd->knowHost() : $this->sshd->forgetHost();
        $this->sshd->useKey($key);
        $this->repos->markerLogs($dir);
        $markers = PullRepoBuilder::markerFiles();
        $knownHosts = (string) file_get_contents($this->sshd->knownHosts());
        $before = PullSnapshot::take($dir);

        $start = microtime(true);
        $this->firstPull();
        $elapsed = microtime(true) - $start;

        $this->assertSame([], PullRepoBuilder::newMarkers($markers), 'the repository\'s core.sshCommand did not run');
        $pull = $this->pullColumns($id);
        $this->assertSame($code, $pull['pull_result'], 'the result code');
        $this->assertSame(self::pullSentence($code, ['n' => 1]), $pull['pull_message']);
        $this->assertSame($knownHosts, (string) file_get_contents($this->sshd->knownHosts()), 'no host key was recorded');

        if ($code === 'pulled') {
            $this->assertSame($new, $this->repos->head($dir));
        } else {
            $this->assertLessThan(10.0, $elapsed, 'refused without waiting for a prompt');
            PullSnapshot::assertUnchanged($before);
        }
    }
}
