<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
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
 *
 * Write access is checked before anything is fetched: a work tree, git
 * directory or file a pull writes that the worker's account cannot write
 * is `not_writable` (a setup sentence, no back-off), nothing is fetched,
 * nothing changes, and Clarion changes no permission. A directory the
 * update writes into that becomes read-only only as the merge starts
 * makes git stop part way: some files written, HEAD unmoved; that is
 * `interrupted`, never a refusal that claims nothing changed.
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

    /**
     * path (relative to the work tree, '' = the work tree) => mode.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function unwritable(): array
    {
        return [
            'the work tree'            => ['', 0555],
            '.git'                     => ['.git', 0555],
            '.git/objects'             => ['.git/objects', 0555],
            'one .git/objects/<xx>'    => ['.git/objects/<xx>', 0555],
            '.git/refs'                => ['.git/refs', 0555],
            '.git/refs/heads'          => ['.git/refs/heads', 0555],
            '.git/logs'                => ['.git/logs', 0555],
            '.git/index'               => ['.git/index', 0444],
            '.git/HEAD'                => ['.git/HEAD', 0444],
            '.git/packed-refs'         => ['.git/packed-refs', 0444],
        ];
    }

    #[Test]
    #[DataProvider('unwritable')]
    public function a_place_the_pull_writes_that_the_account_cannot_write_is_not_writable_and_nothing_is_fetched(string $path, int $mode): void
    {
        $this->skipAsRoot();
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($this->repos->pusher($bare));
        $id = $this->addPullRepo($this->repos, $dir);
        if ($path === '.git/objects/<xx>') {
            $path = self::someObjectDirectory($dir);
        }
        $target = $path === '' ? $dir : $dir.'/'.$path;
        $this->assertFileExists($target, 'premise: the clone has it');
        $this->repos->timeoutLogging($dir);

        $original = fileperms($target) & 07777;
        chmod($target, $mode);
        try {
            $before = PullSnapshot::take($dir);
            $at = $this->firstPull();
            clearstatcache();
            $this->assertSame($mode, fileperms($target) & 07777, 'Clarion changed no permission');
            PullSnapshot::assertUnchanged($before);
        } finally {
            chmod($target, $original);
        }

        $pull = $this->pullColumns($id);
        $this->assertSame('not_writable', $pull['pull_result']);
        $this->assertSame(self::pullSentence('not_writable'), $pull['pull_message']);
        $this->assertSame(0, (int) $pull['pull_failures'], 'a setup reason: no back-off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
        $this->assertNull($pull['pull_fetched_at'], 'nothing was fetched');
        $subcommands = array_map(static fn (array $args): string => self::subcommandOf($args), self::timedGitArgs($this->repos, $dir));
        $this->assertNotContains('fetch', $subcommands, 'no fetch ran');
    }

    #[Test]
    public function a_directory_the_update_writes_into_made_read_only_as_the_merge_starts_is_interrupted(): void
    {
        $this->skipAsRoot();
        $bare = $this->repos->bareRemote();
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1, ['a.txt' => "a, first\n", 'sub/b.txt' => "b, first\n"]);
        $dir = $this->repos->clone($bare);
        // The update changes a.txt and sub/b.txt; git writes a.txt first.
        $new = $this->repos->pushCommits($pusher, 1, ['a.txt' => "a, updated\n", 'sub/b.txt' => "b, updated\n"]);
        $id = $this->addPullRepo($this->repos, $dir);
        $from = $this->repos->head($dir);
        file_put_contents($dir.'/mine.txt', "the user's own file\n");
        file_put_contents($dir.'/sub/mine.txt', "the user's own file in sub\n");
        $mode = fileperms($dir.'/sub') & 07777;
        $this->repos->actOn($dir, 'merge', 'chmod', 'sub', '0555');

        try {
            $at = $this->firstPull();
            clearstatcache();
            $this->assertSame(0555, fileperms($dir.'/sub') & 07777, 'Clarion changed no permission');
        } finally {
            chmod($dir.'/sub', $mode);
        }

        $this->assertTrue($this->repos->actedOn($dir), 'premise: sub was made read-only as the merge started');
        $this->assertSame("a, updated\n", file_get_contents($dir.'/a.txt'), 'premise: git wrote part of the update');
        $this->assertSame("b, first\n", file_get_contents($dir.'/sub/b.txt'), 'premise: git could not write sub/b.txt');
        $this->assertSame($from, $this->repos->head($dir), 'premise: HEAD did not move');
        $this->assertFileDoesNotExist($dir.'/.git/index.lock', 'premise: git left no lock');

        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result'], 'part of the update was written: not a refusal');
        $this->assertSame(self::pullSentence('interrupted'), $pull['pull_message']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_interrupted_at'])->toDateTimeString());
        $this->assertSame($from, $pull['pull_update_from']);
        $this->assertSame($new, $pull['pull_update_to']);
        $this->assertSame(0, (int) $pull['pull_failures']);
        $this->assertSame("the user's own file\n", file_get_contents($dir.'/mine.txt'), 'the user\'s bytes are untouched');
        $this->assertSame("the user's own file in sub\n", file_get_contents($dir.'/sub/mine.txt'), 'the user\'s bytes are untouched');
    }

    private function skipAsRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: a read-only mode does not stop root from writing');
        }
    }

    /** An existing two-hex-digit directory under .git/objects (relative to the work tree). */
    private static function someObjectDirectory(string $dir): string
    {
        foreach (scandir($dir.'/.git/objects') ?: [] as $entry) {
            if (preg_match('/^[0-9a-f]{2}$/', $entry) === 1 && is_dir($dir.'/.git/objects/'.$entry)) {
                return '.git/objects/'.$entry;
            }
        }
        self::fail('premise: the clone has a loose object directory');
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
