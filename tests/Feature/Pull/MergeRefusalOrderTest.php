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
 * A merge that git refuses is classified by git's own text before the
 * consistency check: another program's `index.lock`, created just before
 * the merge (`git-act-on`), is `busy`, not `interrupted`; a git directory
 * made read-only at that point is `not_writable`. In both cases HEAD stays where it was and the mark is
 * not set.
 *
 * Another program's lock on the branch ref is different: git takes it only
 * after it has written the work tree, so that end is `interrupted`, never
 * `busy`, and the user's own files and the lock are left as they were.
 */
class MergeRefusalOrderTest extends TestCase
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
    public function another_programs_lock_taken_just_before_the_merge_is_busy_not_interrupted(): void
    {
        [$dir, $id, $from, $new] = $this->cloneWithPushedCommits();
        $this->repos->actOn($dir, 'merge', 'lock');

        $at = $this->firstPull();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the lock was created at the merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('busy', $pull['pull_result']);
        $this->assertSame(self::pullSentence('busy'), $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at'], 'not interrupted');
        $this->assertNull($pull['pull_update_from']);
        $this->assertSame(0, (int) $pull['pull_failures'], 'busy is not a failure');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the next attempt is as the claim set it');
        $this->assertSame($from, $this->repos->head($dir), 'HEAD stays where it was');
        $this->assertFileExists($dir.'/.git/index.lock', 'the other program\'s lock is left in place');

        // The other program finishes; the next due attempt is an ordinary
        // pull.
        unlink($dir.'/.git/index.lock');
        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $this->pullAfter();

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame($new, $this->repos->head($dir));
        $this->assertContains('fetch', $this->gitSubcommands($dir));
    }

    #[Test]
    public function another_programs_branch_ref_lock_taken_just_before_the_merge_is_interrupted_not_busy(): void
    {
        [$dir, $id, $from, $new] = $this->cloneWithPushedCommits();
        $userBytes = "the user's own notes\n";
        file_put_contents($dir.'/notes.txt', $userBytes);
        $this->repos->actOn($dir, 'merge', 'lockref', 'refs/heads/main');

        $at = $this->firstPull();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the branch ref lock was created at the merge');
        $this->assertFileDoesNotExist($dir.'/.git/index.lock', 'premise: git left no index lock');
        $this->assertSame($from, $this->repos->head($dir), 'premise: HEAD did not move');
        $this->assertSame("pushed\n", file_get_contents($dir.'/README.md'), 'premise: git wrote the update before it failed on the branch lock');

        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result'], 'part of the update was written: not busy');
        $this->assertSame(self::pullSentence('interrupted'), $pull['pull_message']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_interrupted_at'])->toDateTimeString());
        $this->assertSame($from, $pull['pull_update_from']);
        $this->assertSame($new, $pull['pull_update_to']);
        $this->assertNull($pull['pull_attempt_id']);
        $this->assertSame($userBytes, file_get_contents($dir.'/notes.txt'), 'the user\'s bytes are untouched');
        $this->assertFileExists($dir.'/.git/refs/heads/main.lock', 'the other program\'s lock is left in place');
    }

    #[Test]
    public function a_git_directory_made_read_only_just_before_the_merge_is_not_writable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: mode 0555 does not stop root from writing');
        }
        [$dir, $id, $from] = $this->cloneWithPushedCommits();
        $mode = fileperms($dir.'/.git') & 07777;
        $this->repos->actOn($dir, 'merge', 'chmod', '.git', '0555');

        try {
            $this->firstPull();
        } finally {
            chmod($dir.'/.git', $mode);
        }

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the git directory was made read-only at the merge');
        $pull = $this->pullColumns($id);
        $this->assertSame('not_writable', $pull['pull_result'], 'not busy, not interrupted');
        $this->assertSame(self::pullSentence('not_writable'), $pull['pull_message']);
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertSame(0, (int) $pull['pull_failures'], 'a setup reason sets no back-off');
        $this->assertSame($from, $this->repos->head($dir), 'HEAD stays where it was');
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} dir, project id, head, the remote's new head */
    private function cloneWithPushedCommits(): array
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 2, ['README.md' => "pushed\n"]);
        $id = $this->addPullRepo($this->repos, $dir);

        return [$dir, $id, $this->repos->head($dir), $new];
    }
}
