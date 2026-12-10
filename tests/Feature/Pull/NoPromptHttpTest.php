<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\HttpStandIn;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * An http remote that asks for credentials, pulled through the sweep and
 * the queue: git never prompts and never waits for one. Only the account's
 * own credential helpers (from its home's git config) are asked; the
 * helpers the repository names (generic, URL-scoped, included; each shown
 * live under plain git first) are not. The account helper's value never
 * appears in a process's arguments, and nothing under the account's home
 * changes except through its own helper.
 */
class NoPromptHttpTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    /** A token the account helper carries in its own command line. */
    private const HELPER_TOKEN = 'HELPER-TOKEN-7f3a9c';

    private PullRepoBuilder $repos;

    /** @var list<HttpStandIn> */
    private array $standIns = [];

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
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function a_remote_that_asks_for_credentials_the_account_has_none_of_is_credentials_missing_without_a_prompt(): void
    {
        $remote = $this->standIn(HttpStandIn::unauthorized());
        [$dir, $id] = $this->cloneAt($remote->url());
        $home = (string) config('project-portfolio.pull_home');
        $homeBefore = PullSnapshot::take($home);
        $before = PullSnapshot::take($dir);

        $start = microtime(true);
        $at = $this->firstPull();
        $elapsed = microtime(true) - $start;

        $pull = $this->pullColumns($id);
        $this->assertSame('credentials_missing', $pull['pull_result']);
        $this->assertSame(self::pullSentence('credentials_missing'), $pull['pull_message']);
        $this->assertLessThan(5.0, $elapsed, 'no prompt was waited for');
        $this->assertNotSame([], $remote->requests(), 'premise: the remote was asked');
        $this->assertFalse($remote->sawHeader('Authorization'), 'no credential was sent');
        PullSnapshot::assertUnchanged($before, 'the repository');
        PullSnapshot::assertUnchanged($homeBefore, 'the account\'s home');
        $this->assertSame(1, (int) $pull['pull_failures'], 'a failure that backs off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
    }

    #[Test]
    public function credentials_in_the_address_that_the_remote_refuses_are_credentials_refused(): void
    {
        $remote = $this->standIn(HttpStandIn::unauthorized());
        $address = 'http://pp-user:s3cr3t@'.$remote->hostPort().'/repo.git';
        [$dir, $id] = $this->cloneAt($address);
        $before = PullSnapshot::take($dir);

        $this->repos->timeoutLogging($dir);
        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('credentials_refused', $pull['pull_result']);
        $this->assertSame(self::pullSentence('credentials_refused'), $pull['pull_message']);
        $this->assertTrue($remote->sawHeader('Authorization'), 'premise: the address\'s credentials were sent and refused');
        PullSnapshot::assertUnchanged($before);
        foreach ($this->repos->timeoutLog($dir) as $line) {
            $this->assertStringNotContainsString('s3cr3t', $line, 'the address\'s password is in no process\'s arguments (the fetch is by remote name)');
        }
        $this->assertStringNotContainsString('s3cr3t', json_encode($this->shownProject($id), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function only_the_account_helper_is_asked_and_the_repository_helpers_are_not(): void
    {
        foreach (['credential.helper', 'credential.url.helper', 'credential.include'] as $vector) {
            $control = $this->repos->hostileControl($vector);
            $this->assertTrue($control['live'], "premise: plain git asks the repository's {$vector}");
        }

        $remote = $this->standIn(HttpStandIn::unauthorized());
        [$dir, $id] = $this->cloneAt($remote->url());
        $repoHelpers = $this->repositoryHelpers($dir, $remote);
        $helperLog = $this->accountHelper();
        $home = (string) config('project-portfolio.pull_home');
        $homeBefore = PullSnapshot::take($home);
        $before = PullSnapshot::take($dir);

        $this->repos->timeoutLogging($dir);
        $this->repos->gitLogging($dir);
        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('credentials_refused', $pull['pull_result'], 'the account helper\'s credentials were sent and refused');
        $this->assertSame(self::pullSentence('credentials_refused'), $pull['pull_message']);
        $this->assertSame(['get', 'erase'], self::lines($helperLog), 'the account helper was asked, then told to forget the refused credential');
        foreach ($repoHelpers as $log) {
            $this->assertFileDoesNotExist($log, 'a helper the repository names was not asked');
        }
        PullSnapshot::assertUnchanged($before, 'the repository');
        PullSnapshot::assertUnchanged($homeBefore, 'nothing under the account\'s home changed except through its helper (which writes elsewhere)');
        $this->assertNoHelperValueInArguments($dir);
    }

    #[Test]
    public function a_remote_that_accepts_the_account_helper_is_pulled_and_the_helper_asked_to_store(): void
    {
        $bare = $this->repos->bareRemote('auth-remote');
        $pusher = $this->repos->pusher($bare, 'auth-pusher');
        $remote = $this->standIn(HttpStandIn::smartHttp($bare, requireAuth: true));
        [$dir, $id] = $this->cloneAt($remote->url(), $bare);
        $repoHelpers = $this->repositoryHelpers($dir, $remote);
        $new = $this->repos->pushCommits($pusher);
        $helperLog = $this->accountHelper();

        $this->repos->timeoutLogging($dir);
        $this->repos->gitLogging($dir);
        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame($new, $this->repos->head($dir));
        $this->assertTrue($remote->sawHeader('Authorization'), 'premise: the remote asked and got the account\'s credential');
        $this->assertSame(['get', 'store'], self::lines($helperLog), 'the account helper was asked, then told the credential worked');
        foreach ($repoHelpers as $log) {
            $this->assertFileDoesNotExist($log, 'a helper the repository names was not asked');
        }
        $this->assertNoHelperValueInArguments($dir);
    }

    // ------------------------------------------------------------------

    private function standIn(HttpStandIn $standIn): HttpStandIn
    {
        $this->standIns[] = $standIn;

        return $standIn;
    }

    /**
     * A clone (of $bare, or of a fresh remote) whose origin is $address,
     * added and checked. Returns the directory and the project id.
     *
     * @return array{0: string, 1: string}
     */
    private function cloneAt(string $address, ?string $bare = null): array
    {
        $bare ??= $this->repos->bareRemote('http-remote');
        $dir = $this->repos->clone($bare, 'http-clone-'.bin2hex(random_bytes(3)));
        $this->repos->remoteAddress($dir, $address);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id];
    }

    /**
     * The repository's own helpers: generic, URL-scoped and included, each
     * logging to its own file when asked. Returns those files.
     *
     * @return list<string>
     */
    private function repositoryHelpers(string $dir, HttpStandIn $remote): array
    {
        $root = $this->repos->root();
        $logs = [$root.'/repo-generic.log', $root.'/repo-url.log', $root.'/repo-included.log'];
        $helper = static fn (string $log): string => '!f() { echo "$1" >> '.$log.'; echo username=repo-user; echo password=REPO-SECRET; }; f';
        $included = $root.'/repo-included.gitconfig';
        file_put_contents($included, "[credential]\n\thelper = \"".str_replace(['\\', '"'], ['\\\\', '\\"'], $helper($logs[2]))."\"\n");
        foreach ([
            ['credential.helper', $helper($logs[0])],
            ['credential.'.$remote->base().'.helper', $helper($logs[1])],
            ['include.path', $included],
        ] as [$key, $value]) {
            $this->assertSame(0, $this->repos->plainGit($dir, ['config', '--add', $key, $value])->getExitCode());
        }

        return $logs;
    }

    /**
     * The account's own helper in its home's .gitconfig: it logs its action
     * to a file outside the home and answers with a user and a password; its
     * command line carries HELPER_TOKEN. Returns the log.
     */
    private function accountHelper(): string
    {
        $home = (string) config('project-portfolio.pull_home');
        $log = $this->repos->root().'/account-helper.log';
        $helper = '!f() { : '.self::HELPER_TOKEN.'; echo "$1" >> '.$log.'; if [ "$1" = get ]; then echo username='.PullRepoBuilder::ACCOUNT_USER.'; echo password='.PullRepoBuilder::ACCOUNT_SECRET.'; fi; }; f';
        file_put_contents($home.'/.gitconfig', "[credential]\n\thelper = \"".str_replace(['\\', '"'], ['\\\\', '\\"'], $helper)."\"\n");

        return $log;
    }

    /** No logged process (timeout-logging, git-logging) carries the account helper's value in its arguments. */
    private function assertNoHelperValueInArguments(string $dir): void
    {
        $lines = $this->repos->timeoutLog($dir);
        $this->assertNotSame([], $lines, 'premise: timeout-logging saw the pull\'s processes');
        foreach ($lines as $line) {
            $this->assertStringNotContainsString(self::HELPER_TOKEN, $line, 'the helper\'s value is in no process\'s arguments');
            $this->assertStringNotContainsString(PullRepoBuilder::ACCOUNT_SECRET, $line);
        }
        foreach ($this->gitLog($dir) as $entry) {
            $this->assertStringNotContainsString(self::HELPER_TOKEN, $entry['args']);
            $this->assertStringNotContainsString('credential.', $entry['args'], 'no credential setting on the command line');
        }
    }

    /** @return list<string> */
    private static function lines(string $file): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($file)), static fn (string $l): bool => $l !== ''));
    }
}
