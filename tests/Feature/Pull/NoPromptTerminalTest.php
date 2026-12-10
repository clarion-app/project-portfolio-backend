<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\HttpStandIn;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\SshServer;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A pull worked by a queue worker that has a controlling terminal, as one
 * a person starts from a shell does: the worker runs under a
 * pseudo-terminal (`script`), in a process of its own, booted from the
 * same package application on a database file this test shares with it.
 * Against a key that needs a passphrase, an unknown host key and an http
 * remote asking for credentials, nothing is prompted on the terminal, each
 * pull ends within its limit with its setup sentence, and no git process
 * of the pull could open /dev/tty.
 */
class NoPromptTerminalTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const FETCH_SECONDS = 5;

    /** Text a prompt for a password, passphrase, user name or host key would contain. */
    private const PROMPTS = ['password', 'passphrase', 'username', 'yes/no', 'are you sure'];

    private string $work;

    private PullRepoBuilder $repos;

    private ?SshServer $sshd = null;

    private ?HttpStandIn $http = null;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // A database file, so a worker in another process sees the same rows.
        $this->work = sys_get_temp_dir().'/pp-terminal-'.bin2hex(random_bytes(6));
        mkdir($this->work, 0700, true);
        touch($this->work.'/database.sqlite');
        $app['config']->set('database.connections.sqlite.database', $this->work.'/database.sqlite');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame($this->work.'/database.sqlite', DB::connection()->getDatabaseName(), 'premise: the tables are declared in the shared file');
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        config([
            'project-portfolio.pull_fetch_seconds'  => self::FETCH_SECONDS,
            'project-portfolio.pull_update_seconds' => 5,
            'project-portfolio.pull_seconds'        => 10,
            'project-portfolio.pull_claim_seconds'  => 50,
        ]);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->sshd?->stop();
        $this->http?->stop();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        $this->assertSame([], StandInProcess::leftOver($this->work), 'no worker is left');
        parent::tearDown();
        (new Process(['rm', '-rf', $this->work]))->run();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function remotes(): array
    {
        return [
            'ssh key that needs a passphrase, no agent' => ['passphrase', 'ssh_key_refused'],
            'unknown ssh host key'                      => ['unknown-host', 'unknown_host_key'],
            'http remote asking for credentials'        => ['http-401', 'credentials_missing'],
        ];
    }

    #[Test]
    #[DataProvider('remotes')]
    public function a_worker_with_a_terminal_is_never_prompted(string $remote, string $code): void
    {
        $bare = $this->repos->bareRemote('tty-remote');
        $pusher = $this->repos->pusher($bare, 'tty-pusher');
        $dir = $this->repos->clone($bare, 'tty-clone');
        $this->repos->remoteAddress($dir, $this->address($remote, $bare));
        $this->repos->pushCommits($pusher);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->repos->ttyProbe($dir);

        // Queued by the sweep at the real time (the worker's own clock): a
        // seeding sweep an interval earlier, then one now.
        Carbon::setTestNow(Carbon::now('UTC')->subMinutes(61)->startOfSecond());
        $this->pullSweep();
        Carbon::setTestNow();
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: the sweep queued one pull job');

        [$worker, $typescript] = $this->workUnderATerminal();

        $this->assertSame(0, $worker->getExitCode(), "the worker ran:\n".$typescript.$worker->getErrorOutput());
        $this->assertSame("worker tty: open\n", (string) @file_get_contents($this->work.'/worker-tty'), 'premise: the worker has a controlling terminal');
        $this->assertSame(0, DB::table('jobs')->count(), "premise: the worker took the job:\n".$typescript);
        foreach (self::PROMPTS as $prompt) {
            $this->assertStringNotContainsStringIgnoringCase($prompt, $typescript, 'nothing was prompted on the terminal');
        }

        $pull = $this->pullColumns($id);
        $this->assertSame($code, $pull['pull_result'], "the result:\n".$typescript);
        $this->assertSame(self::pullSentence($code), $pull['pull_message']);
        $took = Carbon::parse($pull['pull_started_at'])->diffInSeconds(Carbon::parse($pull['pull_result_at']), true);
        $this->assertLessThanOrEqual(self::FETCH_SECONDS + 8, $took, 'the pull ended within its limit');

        $probes = $this->repos->ttyLog($dir);
        $this->assertNotSame([], $probes, 'premise: the probe saw the pull\'s git processes');
        $this->assertSame(array_fill(0, count($probes), 'tty: none'), $probes, 'no git process of the pull could open /dev/tty');
    }

    // ------------------------------------------------------------------

    private function address(string $remote, string $bare): string
    {
        if ($remote === 'http-401') {
            $this->http = HttpStandIn::unauthorized();

            return $this->http->url();
        }

        $this->sshd = SshServer::start();
        config(['project-portfolio.ssh_binary' => $this->sshd->wrapper()]);
        if ($remote === 'passphrase') {
            $this->sshd->knowHost();
            $this->sshd->useKey('passphrase');
        } else {
            $this->sshd->forgetHost();
            $this->sshd->useKey('good');
        }

        return $this->sshd->url($bare);
    }

    /**
     * One worker, `queue:work --once`, under `script`: a pseudo-terminal
     * becomes its controlling terminal. Returns the finished process and
     * what the terminal showed.
     *
     * @return array{0: Process, 1: string}
     */
    private function workUnderATerminal(): array
    {
        $configFile = $this->work.'/config.json';
        file_put_contents($configFile, json_encode([
            'app.key'                    => config('app.key'),
            'database'                   => config('database'),
            'queue'                      => config('queue'),
            'cache'                      => config('cache'),
            'clarion'                    => config('clarion'),
            'eloquent-multichain-bridge' => config('eloquent-multichain-bridge'),
            'project-portfolio'          => config('project-portfolio'),
        ], JSON_THROW_ON_ERROR));

        $root = dirname(__DIR__, 3);
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            $root.'/tests/Support/PullStandIns/terminal-worker.php',
            $root,
            $configFile,
            $this->work.'/worker-tty',
        ]));
        $typescript = $this->work.'/typescript';

        $process = new Process(['script', '-qefc', $command, $typescript], $this->work, PullRepoBuilder::WITHOUT_INHERITED);
        $process->setTimeout(60);
        $process->run();

        return [$process, (string) @file_get_contents($typescript).$process->getOutput()];
    }
}
