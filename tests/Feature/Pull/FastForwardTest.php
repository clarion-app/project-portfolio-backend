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
 * A remote's new commits are fast-forwarded through the scheduled sweep and
 * the queue: HEAD moves to the remote's commit, the user's own unstaged and
 * staged changes on paths the update does not touch are kept byte for byte,
 * the result and the fetch figures are recorded on this node's row, and the
 * project is made due for a check. Nothing but the one tracking ref is
 * fetched (no tags, no prune, no other branch, no `origin/HEAD`), and the
 * shared project record changes only through the following scan.
 */
class FastForwardTest extends TestCase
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
    public function the_remotes_new_commits_are_fast_forwarded_and_the_users_own_changes_are_kept(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);

        // Two more tracked files, and two more remote branches the clone
        // tracks, pushed by the clone itself.
        $this->repos->builder()->commit($dir, 'Two files', ['a.txt' => "a\n", 'b.txt' => "b\n"]);
        $this->mustGit($dir, ['push', '-q', 'origin', 'HEAD:refs/heads/main', 'HEAD:refs/heads/other', 'HEAD:refs/heads/gone']);
        $this->mustGit($dir, ['update-ref', '-d', '--no-deref', 'refs/remotes/origin/HEAD']);
        $this->assertNull($this->repos->rev($dir, 'refs/remotes/origin/HEAD'), 'premise: no origin/HEAD in the clone');
        $other = $this->repos->rev($dir, 'refs/remotes/origin/other');
        $gone = $this->repos->rev($dir, 'refs/remotes/origin/gone');
        $this->assertNotNull($gone, 'premise: the clone tracks origin/gone');

        // Elsewhere: `gone` deleted, `other` moved, a tag added, then two
        // commits on main.
        $pusher = $this->repos->pusher($remote);
        $new = $this->repos->pushCommits($pusher, 2);
        $side = $this->repos->pusher($remote, 'side-pusher');
        $this->mustGit($side, ['checkout', '-q', '-b', 'other', 'origin/other']);
        $this->repos->pushCommits($side, 1, [], 'other');
        $this->mustGit($side, ['tag', 'v-new']);
        $this->mustGit($side, ['push', '-q', 'origin', 'refs/tags/v-new', ':refs/heads/gone']);
        $from = $this->repos->head($dir);

        $id = $this->addPullRepo($this->repos, $dir);

        // The user's own work on paths the update does not touch: an
        // unstaged change to README.md and a staged change to a.txt.
        file_put_contents($dir.'/README.md', "mine, not staged\n");
        file_put_contents($dir.'/a.txt', "mine, staged\n");
        $this->mustGit($dir, ['add', 'a.txt']);
        $stagedEntry = $this->mustGit($dir, ['ls-files', '-s', '--', 'a.txt']);
        $readmeBytes = file_get_contents($dir.'/README.md');
        $aBytes = file_get_contents($dir.'/a.txt');

        $checkedBefore = $this->locationRow($id)['next_check_at'];
        $bridge = $this->enableRecordingBridge();

        $at = $this->firstPull();

        $this->assertSame($new, $this->repos->head($dir), 'HEAD is the remote\'s commit');
        $this->assertSame("pushed 1\n", @file_get_contents($dir.'/pushed-1.txt'), 'the first pushed file is checked out');
        $this->assertSame("pushed 2\n", @file_get_contents($dir.'/pushed-2.txt'), 'the second pushed file is checked out');
        $this->assertSame($readmeBytes, file_get_contents($dir.'/README.md'), 'the unstaged change is byte-identical');
        $this->assertSame($aBytes, file_get_contents($dir.'/a.txt'), 'the staged file\'s bytes are identical');
        $this->assertSame($stagedEntry, $this->mustGit($dir, ['ls-files', '-s', '--', 'a.txt']), 'the staged index entry (blob and mode) is identical');
        $this->assertSame(
            [' M README.md', 'M  a.txt'],
            array_values(array_filter(explode("\n", $this->mustGit($dir, ['status', '--porcelain', '--untracked-files=no'], trim: false)))),
            'git status shows only the user\'s own changes'
        );

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame(self::pullSentence('pulled', ['n' => 2]), $pull['pull_message']);
        $this->assertSame(2, (int) $pull['pull_commits']);
        $this->assertSame(0, (int) $pull['pull_ahead']);
        $this->assertSame(0, (int) $pull['pull_behind']);
        $this->assertSame(0, (int) $pull['pull_failures']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_fetched_at'])->toDateTimeString(), 'pull_fetched_at is the pull\'s time');
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_result_at'])->toDateTimeString());
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the next pull is an interval after this one');
        $this->assertNull($pull['pull_attempt_id'], 'the lease is released');
        $this->assertNull($pull['pull_until']);
        $this->assertNull($pull['pull_phase']);
        $this->assertNull($pull['pull_queued_token']);
        $this->assertNull($pull['pull_update_from'], 'from/to are kept only for an interrupted pull');
        $this->assertNull($pull['pull_update_to']);
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertNotNull($pull['pull_remote_key']);

        $row = $this->locationRow($id);
        $this->assertNotSame($checkedBefore, $row['next_check_at'], 'premise: the check was due later');
        $this->assertSame($at->toDateTimeString(), Carbon::parse($row['next_check_at'])->toDateTimeString(), 'the project is due for a check now');

        $this->assertNull($this->repos->rev($dir, 'refs/tags/v-new'), 'no tag fetched');
        $this->assertSame($gone, $this->repos->rev($dir, 'refs/remotes/origin/gone'), 'nothing pruned');
        $this->assertSame($other, $this->repos->rev($dir, 'refs/remotes/origin/other'), 'no other remote-tracking ref moved');
        $this->assertNull($this->repos->rev($dir, 'refs/remotes/origin/HEAD'), 'no origin/HEAD created');
        $this->assertSame($new, $this->repos->rev($dir, 'refs/remotes/origin/main'), 'the tracking ref is the remote\'s commit');
        $this->assertFileDoesNotExist($dir.'/.git/FETCH_HEAD', 'no FETCH_HEAD written');

        $this->assertSame([], $bridge->streams(), 'the pull itself publishes nothing');

        // The scan then shares the new facts.
        $this->scanAt(Carbon::now('UTC'), $id);
        $git = $this->shownProject($id)['git'];
        $this->assertSame('Pushed commit 2', $git['last_commit_subject'], 'the shared last commit is the pulled one');
        $this->assertSame(0, $git['behind']);
        $this->assertNotSame([], $bridge->streams(), 'premise: the scan publishes through the bridge');
        $this->assertNotSame($from, $new);
    }

    /** Plain git in $dir (the repository's own settings); fails on an error; its output (trimmed unless asked not to). */
    private function mustGit(string $dir, array $args, bool $trim = true): string
    {
        $process = $this->repos->plainGit($dir, $args);
        $this->assertSame(0, $process->getExitCode(), 'git '.implode(' ', $args).': '.$process->getErrorOutput());

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }
}
