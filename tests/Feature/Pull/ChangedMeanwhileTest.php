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
 * The user acts while a pull runs, at an exact step (`git-act-on`), and
 * nothing of theirs is lost:
 *
 * (a) a commit made after the last read-only check (`check-attr --source`)
 *     is seen by the re-read before the merge: `changed_meanwhile`, no
 *     merge runs, the commit stays HEAD;
 * (b) bytes written to an update path just before the merge, and (b') the
 *     same path staged, are refused by git: `update_failed` with git's own
 *     (redacted) text, the user's bytes and index entry kept, HEAD at
 *     `from`;
 * (c) a commit made just before the merge makes git refuse the fast-forward:
 *     `changed_meanwhile`, nothing lost.
 *
 * Every git process is seen through `timeout-logging` (git itself is the
 * acting wrapper).
 */
class ChangedMeanwhileTest extends TestCase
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
    public function a_commit_after_the_last_read_only_check_is_changed_meanwhile_and_no_merge_runs(): void
    {
        [$dir, $id, $from] = $this->cloneWithPushedCommits();
        $origHead = @file_get_contents($dir.'/.git/ORIG_HEAD');
        $this->repos->actOn($dir, 'check-attr', 'commit', '', 'The user commits meanwhile', '--source');
        $this->repos->timeoutLogging($dir);

        $this->firstPull();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the user committed at the last read-only check');
        $pull = $this->pullColumns($id);
        $this->assertSame('changed_meanwhile', $pull['pull_result']);
        $this->assertSame(self::pullSentence('changed_meanwhile'), $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertNotContains('merge', $this->timedSubcommands($dir), 'no merge ran');

        $head = $this->repos->head($dir);
        $this->assertNotSame($from, $head, 'HEAD is the user\'s commit');
        $this->assertSame($from, $this->repos->rev($dir, 'HEAD^'), 'the user\'s commit sits on the checked head');
        $this->assertSame('The user commits meanwhile', $this->subject($dir, 'HEAD'));
        $this->assertSame($head, $this->repos->rev($dir, 'refs/heads/main'), 'the branch was not moved by Clarion');
        $this->assertSame($origHead, @file_get_contents($dir.'/.git/ORIG_HEAD'), 'ORIG_HEAD unchanged');
        $this->assertSame(0, (int) $pull['pull_failures']);
    }

    #[Test]
    public function bytes_written_to_an_update_path_just_before_the_merge_are_kept_and_git_refuses(): void
    {
        [$dir, $id, $from] = $this->cloneWithPushedCommits();
        $this->repos->actOn($dir, 'merge', 'write', 'README.md', "the user's bytes\n");

        $this->firstPull();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the user wrote the file at the merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('update_failed', $pull['pull_result']);
        $this->assertUpdateFailedMessage((string) $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at'], 'consistent at from: not interrupted');
        $this->assertSame("the user's bytes\n", file_get_contents($dir.'/README.md'), 'the user\'s bytes are kept');
        $this->assertSame($from, $this->repos->head($dir), 'HEAD is still from');
    }

    #[Test]
    public function an_update_path_staged_just_before_the_merge_is_kept_and_git_refuses(): void
    {
        [$dir, $id, $from] = $this->cloneWithPushedCommits();
        $this->repos->actOn($dir, 'merge', 'stage', 'README.md', "the user's staged bytes\n");

        $this->firstPull();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the user wrote and staged the file at the merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('update_failed', $pull['pull_result']);
        $this->assertUpdateFailedMessage((string) $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at'], 'consistent at from: not interrupted');
        $this->assertSame("the user's staged bytes\n", file_get_contents($dir.'/README.md'), 'the user\'s bytes are kept');
        $staged = trim($this->repos->plainGit($dir, ['ls-files', '-s', '--', 'README.md'])->getOutput());
        $blob = trim($this->repos->plainGit($dir, ['hash-object', '--', 'README.md'])->getOutput());
        $this->assertStringContainsString($blob, $staged, 'the staged blob is kept in the index');
        $this->assertSame($from, $this->repos->head($dir), 'HEAD is still from');
    }

    #[Test]
    public function a_commit_just_before_the_merge_makes_git_refuse_the_fast_forward_and_nothing_is_lost(): void
    {
        [$dir, $id, $from] = $this->cloneWithPushedCommits();
        $this->repos->actOn($dir, 'merge', 'commit', '', 'The user commits at the merge');

        $this->firstPull();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the user committed at the merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('changed_meanwhile', $pull['pull_result']);
        $this->assertSame(self::pullSentence('changed_meanwhile'), $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at'], 'consistent with the user\'s HEAD');
        $this->assertSame('The user commits at the merge', $this->subject($dir, 'HEAD'), 'the user\'s commit is HEAD');
        $this->assertSame($from, $this->repos->rev($dir, 'HEAD^'));
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: string} dir, project id, head */
    private function cloneWithPushedCommits(): array
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $this->repos->pushCommits($this->repos->pusher($remote), 2, ['README.md' => "pushed\n"]);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id, $this->repos->head($dir)];
    }

    private function assertUpdateFailedMessage(string $message): void
    {
        $prefix = self::pullSentence('update_failed', ['git' => '']);
        $this->assertStringStartsWith($prefix, $message, 'the documented sentence with git\'s text');
        $this->assertStringContainsString('Your local changes', $message, 'git\'s own refusal, from its real failure path');
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        $this->assertStringNotContainsString($this->repos->root(), $message, 'no path in the message');
    }

    /** @return list<string> the subcommand of every git process the pull started in $dir */
    private function timedSubcommands(string $dir): array
    {
        return array_map(static fn (array $args): string => self::subcommandOf($args), self::timedGitArgs($this->repos, $dir));
    }

    private function subject(string $dir, string $rev): string
    {
        return trim($this->repos->plainGit($dir, ['log', '-1', '--format=%s', $rev])->getOutput());
    }
}
