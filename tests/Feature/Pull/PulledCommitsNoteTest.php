<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Pulled commits reach the change notes through the existing path only:
 * the pull makes the project due for a check, the check sees the new
 * head, and the next note (under the hourly rule) names the pulled
 * commits. The pull job itself asks no model and writes no note column.
 * With the hourly rule closed, the pulled commits wait for the next note.
 */
class PulledCommitsNoteTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;

    private PullRepoBuilder $repos;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        $this->owner = $this->makeUser();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        try {
            Carbon::setTestNow();
            $this->stopStandIns();
            $this->repos->cleanup();
            $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function a_pull_of_two_commits_is_noted_once_by_the_next_note_naming_both(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('Two commits arrived.')]);
        [$dir, $id, $pusher] = $this->describedClone($s);

        $this->repos->pushCommits($pusher, 2);
        $at = $this->checkedThenPulled($id, $s);
        $this->assertSame(2, (int) $this->pullColumns($id)['pull_commits'], 'premise: two commits pulled');
        $this->assertSame($this->repos->head($pusher), $this->repos->head($dir));

        // A minute later the scan checks it: the pull made it due.
        $next = $at->copy()->addMinute();
        Carbon::setTestNow($next);
        $this->runScan();
        $this->assertSame($next->toDateTimeString(), Carbon::parse($this->locationRow($id)['last_checked_at'])->toDateTimeString(), 'the pull made the project due for a check');
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();

        $text = $this->oneNoteRequest($s, 0);
        $this->assertSame(['Pushed commit 2', 'Pushed commit 1'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the note names both pulled commits');
        $this->assertCount(1, $this->notesOf($id), 'one note');
        $this->assertSame('Two commits arrived.', $this->notesOf($id)[0]['text']);

        // Nothing more is asked for the same commits.
        $this->scanAndNote($id);
        $this->assertCount(1, self::noteRequests($s), 'no second request');
    }

    #[Test]
    public function with_the_hourly_rule_closed_a_pull_makes_no_request_and_the_next_note_after_the_hour_names_the_pulled_commits(): void
    {
        [$s] = $this->chosenStandIn([
            ModelStandIn::ok('Described.'),
            ModelStandIn::ok('A local change.'),
            ModelStandIn::ok('Pulled later.'),
        ]);
        [$dir, $id, $pusher] = $this->describedClone($s);

        // A note now: the hourly rule closes.
        $this->repos->builder()->commit($dir, 'Local change', ['local.txt' => "l\n"]);
        $this->assertTrue($this->repos->plainGit($dir, ['push', '-q', 'origin', 'HEAD:refs/heads/main'])->isSuccessful(), 'premise: pushed');
        $this->assertTrue($this->repos->plainGit($pusher, ['pull', '-q', '--ff-only', 'origin', 'main'])->isSuccessful(), 'premise: the pusher has it');
        $this->assertSame('queued', $this->scanAndNote($id), 'premise: the local change is noted');
        $this->assertCount(1, self::noteRequests($s), 'premise: one note request');
        $notedAt = Carbon::now('UTC');

        // Ten minutes later: two commits pulled through Pull now, then checked.
        $this->repos->pushCommits($pusher, 2);
        $pullAt = $notedAt->copy()->addMinutes(10)->startOfSecond();
        Carbon::setTestNow($pullAt);
        $requests = count($s->requests());
        $notes = $this->noteColumns($id);
        $this->postPullNow($id)->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled');
        $this->assertSame($requests, count($s->requests()), 'the pull job asks no model');
        $this->assertSame($notes, $this->noteColumns($id), 'the pull job writes no note column');

        Carbon::setTestNow($pullAt->copy()->addMinute());
        $this->runScan();
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed for the pulled commits');
        $this->describeAndWork();
        $this->assertCount(1, self::noteRequests($s), 'no request while the hourly rule is closed');
        $this->assertCount(1, $this->notesOf($id));

        // After the hour, the next note names the pulled commits.
        $this->scanAt($notedAt->copy()->addMinutes(61), $id);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();
        $text = $this->oneNoteRequest($s, 1, 'after the hour: ');
        $this->assertSame(['Pushed commit 2', 'Pushed commit 1'], $this->sectionLines($text, 'COMMIT SUBJECTS'));
        $this->assertCount(2, $this->notesOf($id));
    }

    // ------------------------------------------------------------------

    /**
     * A clone of a fresh remote, added by the owner, checked and described
     * (so the requests that follow are note requests). Returns the
     * directory, the project id and a pusher.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function describedClone(ModelStandIn $s): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $id = $this->addPullRepo($this->repos, $dir, $this->owner);
        $this->describedFirst($id, $s);
        $this->assertNotNull($this->noteColumns($id)['note_base_fingerprint'], 'premise: the note starting point is set');

        return [$dir, $id, $pusher];
    }

    /**
     * The first pull time seeded, then at the due time a scan sweep that
     * checks the project, then the pull through the sweep and the queue.
     * The pull job asks no model and writes no note column. Returns the
     * time of the pull.
     */
    private function checkedThenPulled(string $id, ModelStandIn $s): Carbon
    {
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $at = Carbon::now('UTC')->addMinutes(61)->startOfSecond();
        Carbon::setTestNow($at);
        $this->runScan();
        $this->assertSame($at->toDateTimeString(), Carbon::parse($this->locationRow($id)['last_checked_at'])->toDateTimeString(), 'premise: checked just before the pull');

        $requests = count($s->requests());
        $notes = $this->noteColumns($id);
        $this->pullAndWork();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: pulled');
        $this->assertSame($requests, count($s->requests()), 'the pull job asks no model');
        $this->assertSame($notes, $this->noteColumns($id), 'the pull job writes no note column');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'the pull writes no note');

        return $at;
    }
}
