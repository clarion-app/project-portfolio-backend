<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The read of the account's own credential helpers is a pull process like
 * every other: started by the pull runner as `setsid --wait timeout
 * --kill-after=5 <s> git …` (no controlling terminal, its whole process
 * group time-limited), never as a bare git process of its own.
 *
 * The read runs in a fresh temporary directory, so the logging wrappers
 * (which name their log after the working directory) write it to a log of
 * its own; the test finds it by the account file it names.
 */
class AccountHelperReadTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    /** @var list<string> */
    private array $logsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        $this->logsBefore = self::logs();
    }

    protected function tearDown(): void
    {
        foreach (array_diff(self::logs(), $this->logsBefore) as $log) {
            @unlink($log);
        }
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function the_account_helper_read_runs_under_setsid_and_timeout_like_every_pull_process(): void
    {
        $home = $this->repos->accountHome();
        config(['project-portfolio.pull_home' => $home]);

        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 1);
        $id = $this->addPullRepo($this->repos, $dir);

        $git = $this->repos->gitLogging($dir);
        $this->repos->timeoutLogging($dir);
        $this->firstPull();

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: the pull ran');
        $this->assertSame($new, $this->repos->head($dir));

        // The git processes that read the account's files, wherever they ran.
        $reads = [];
        foreach (array_diff(self::logs('git-logging'), $this->logsBefore) as $log) {
            $content = (string) file_get_contents($log);
            if (str_contains($content, 'config --file '.$home.'/.gitconfig')) {
                $reads[] = $log;
            }
        }
        $this->assertNotSame([], $reads, 'premise: git read the account\'s .gitconfig');

        foreach ($reads as $log) {
            $timed = str_replace('/pp-git-logging-', '/pp-timeout-logging-', $log);
            $this->assertFileExists($timed, 'the account read was started through timeout');
            $lines = array_values(array_filter(explode("\n", (string) file_get_contents($timed))));
            $this->assertNotSame([], $lines);
            foreach ($lines as $line) {
                $this->assertMatchesRegularExpression(
                    '/^pid: \d+ args: --kill-after=5 \d+ '.preg_quote($git, '/').' --no-pager /',
                    $line,
                    'timeout --kill-after=5 <s> <git> --no-pager …'
                );
            }
        }
    }

    /** @return list<string> the wrappers' logs in /tmp ($kind: one wrapper, or both) */
    private static function logs(?string $kind = null): array
    {
        $kinds = $kind === null ? ['git-logging', 'timeout-logging'] : [$kind];
        $logs = [];
        foreach ($kinds as $k) {
            foreach (glob('/tmp/pp-'.$k.'-*.log') ?: [] as $log) {
                $logs[] = $log;
            }
        }

        return $logs;
    }
}
