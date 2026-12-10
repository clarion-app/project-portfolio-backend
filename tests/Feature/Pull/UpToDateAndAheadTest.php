<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A repository with nothing to pull: up to date, or ahead only. Each
 * changes nothing beyond what the fetch records, sets no back-off, records
 * the fetch time, and makes the project due for a check only when the
 * tracking ref moved.
 */
class UpToDateAndAheadTest extends TestCase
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
    public function up_to_date_changes_nothing_and_leaves_the_check_time_alone(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $id = $this->addPullRepo($this->repos, $dir);
        $head = $this->repos->head($dir);
        $nextCheck = $this->locationRow($id)['next_check_at'];
        $before = PullSnapshot::take($dir);

        $at = $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('up_to_date', $pull['pull_result']);
        $this->assertSame(self::pullSentence('up_to_date'), $pull['pull_message']);
        $this->assertSame(0, (int) $pull['pull_ahead']);
        $this->assertSame(0, (int) $pull['pull_behind']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_fetched_at'])->toDateTimeString(), 'the fetch time is recorded');
        $this->assertSame(0, (int) $pull['pull_failures'], 'no back-off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertSame($head, $this->repos->head($dir));
        $this->assertSame($nextCheck, $this->locationRow($id)['next_check_at'], 'neither the branch nor the tracking ref moved: the check time is left alone');
    }

    #[Test]
    public function up_to_date_after_the_tracking_ref_moved_makes_the_project_due_for_a_check(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $old = $this->repos->head($dir);
        // The branch's commit reached the remote without this clone's
        // tracking ref seeing it (pushed, then the tracking ref put back).
        $this->repos->builder()->commit($dir, 'Local, pushed elsewhere', ['local.txt' => "local\n"]);
        $this->assertSame(0, $this->repos->plainGit($dir, ['push', '-q', 'origin', 'HEAD:refs/heads/main'])->getExitCode());
        $this->assertSame(0, $this->repos->plainGit($dir, ['update-ref', 'refs/remotes/origin/main', $old])->getExitCode());
        $head = $this->repos->head($dir);
        $id = $this->addPullRepo($this->repos, $dir);
        $before = PullSnapshot::take($dir);

        $at = $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('up_to_date', $pull['pull_result']);
        $this->assertSame(self::pullSentence('up_to_date'), $pull['pull_message']);
        $this->assertSame($head, $this->repos->rev($dir, 'refs/remotes/origin/main'), 'premise: the fetch moved the tracking ref');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertSame($head, $this->repos->head($dir));
        $this->assertSame($at->toDateTimeString(), Carbon::parse($this->locationRow($id)['next_check_at'])->toDateTimeString(), 'the tracking ref moved: due for a check now');
        $this->assertSame(0, (int) $pull['pull_failures']);
    }

    #[Test]
    public function ahead_only_says_so_and_pulls_nothing(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        foreach ([1, 2, 3] as $k) {
            $this->repos->builder()->commit($dir, "Local commit {$k}", ["local-{$k}.txt" => "local {$k}\n"]);
        }
        $head = $this->repos->head($dir);
        $id = $this->addPullRepo($this->repos, $dir);
        $nextCheck = $this->locationRow($id)['next_check_at'];
        $origHead = @file_get_contents($dir.'/.git/ORIG_HEAD');
        $before = PullSnapshot::take($dir);

        $at = $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('ahead', $pull['pull_result']);
        $this->assertSame(self::pullSentence('ahead', ['m' => 3]), $pull['pull_message']);
        $this->assertSame(3, (int) $pull['pull_ahead']);
        $this->assertSame(0, (int) $pull['pull_behind']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_fetched_at'])->toDateTimeString());
        $this->assertSame(0, (int) $pull['pull_failures'], 'no back-off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertSame($head, $this->repos->head($dir));
        $this->assertSame($origHead, @file_get_contents($dir.'/.git/ORIG_HEAD'));
        $this->assertSame($nextCheck, $this->locationRow($id)['next_check_at'], 'nothing moved: the check time is left alone');
    }
}
