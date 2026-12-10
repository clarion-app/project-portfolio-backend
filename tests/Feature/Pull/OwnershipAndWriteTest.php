<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * git's own ownership check stands: a repository git refuses because it
 * belongs to another account is not pulled (`other_owner`, a setup
 * sentence), nothing is fetched, and no `safe.directory` is written
 * anywhere. git's real check is made to fail with git's own test switch
 * (`git-assume-other-owner`, as git's suite does), since a repository of
 * another account needs root.
 */
class OwnershipAndWriteTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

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
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function a_repository_git_refuses_as_another_accounts_is_other_owner_and_nothing_overrides_it(): void
    {
        $bare = $this->repos->bareRemote();
        $pusher = $this->repos->pusher($bare);
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($pusher);
        $id = $this->addPullRepo($this->repos, $dir);
        $home = (string) config('project-portfolio.pull_home');

        $wrapper = $this->repos->assumeOtherOwner();
        $this->repos->timeoutLogging($dir);

        // Control: the refusal is git's ownership check and nothing else.
        $refused = $this->plain([$wrapper, 'status', '--porcelain'], $dir);
        $this->assertNotSame(0, $refused->getExitCode());
        $this->assertStringContainsString('detected dubious ownership', $refused->getErrorOutput(), 'premise: git refuses the repository as another account\'s');
        $lifted = $this->plain([$wrapper, '-c', 'safe.directory='.$dir, 'status', '--porcelain'], $dir);
        $this->assertSame(0, $lifted->getExitCode(), 'premise: safe.directory would lift it: '.$lifted->getErrorOutput());

        $before = PullSnapshot::take($dir);
        $homeBefore = PullSnapshot::take($home);
        $system = @file_get_contents('/etc/gitconfig');

        $at = $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('other_owner', $pull['pull_result']);
        $this->assertSame(self::pullSentence('other_owner'), $pull['pull_message']);
        $this->assertSame(0, (int) $pull['pull_failures'], 'a setup refusal: no back-off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());

        $subcommands = array_map(static fn (array $args): string => self::subcommandOf($args), self::timedGitArgs($this->repos, $dir));
        $this->assertNotSame([], $subcommands, 'premise: the pull started git');
        $this->assertNotContains('fetch', $subcommands, 'nothing was fetched');
        foreach ($this->repos->timeoutLog($dir) as $line) {
            $this->assertStringNotContainsString('safe.directory', $line, 'no process was told to trust the directory');
        }

        PullSnapshot::assertUnchanged($before, 'the repository, its config included');
        PullSnapshot::assertUnchanged($homeBefore, 'the account\'s global config files');
        $this->assertStringNotContainsString('safe', (string) @file_get_contents($home.'/.gitconfig'));
        $this->assertStringNotContainsString('safe', (string) @file_get_contents($dir.'/.git/config'));
        $this->assertSame($system, @file_get_contents('/etc/gitconfig'), 'the system config is unchanged');
    }

    /** A plain program in $cwd as a person runs it (no user or system git config). */
    private function plain(array $command, string $cwd): Process
    {
        $process = new Process($command, $cwd, PullRepoBuilder::WITHOUT_INHERITED + [
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
        ]);
        $process->setTimeout(30);
        $process->run();

        return $process;
    }
}
