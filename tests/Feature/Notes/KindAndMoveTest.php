<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * The starting point follows the project's kind and its node, set
 * silently by the scan.
 *
 * A repository whose `.git` is removed gets a plain starting point (with
 * its listing) at its next check, whatever was owed before, and a git one
 * again once `.git` is back. A freshly added project has no hour anchor. A
 * project moved to another node through the real move path starts there
 * with no starting point and the move's time as its hour anchor; its first
 * check there sets the starting point silently and moves the anchor to
 * that check's time. The old node's row goes with its next sweep.
 *
 * With notes: a `.git` removed while a note job is on its way makes no
 * request and is not counted, and the starting point becomes the plain
 * directory as it is (no note for the switch). A project moved to node B
 * keeps its notes and shows them there; the move itself gets no note; B
 * writes no note within an hour of its own first check (so none within an
 * hour of A's last note), even when A's last note has not reached B; and
 * B's note is written with B's model and counted on B.
 */
class KindAndMoveTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private GitRepoBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function removing_and_restoring_git_switches_the_starting_point_kind_silently(): void
    {
        $dir = $this->builder->repo('switch', 'README.md', "hello\n");
        $first = $this->builder->head($dir);
        $id = $this->addRepo($this->builder, $dir);
        $this->assertGitStartingPoint($id, self::gitNotePrint($first, 'main'), $first, 'main', false, 0, Carbon::now('UTC'), context: 'added: ');
        $this->assertNoteColumns($id, ['note_hour_from' => null], context: 'added: ');

        // A change is owed when .git goes away.
        $head = $this->builder->commit($dir, 'Second', ['src/a.php' => "<?php\n"]);
        $owedAt = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        $this->scanAt($owedAt, $id);
        $this->assertNoteColumns($id, ['note_seen_fingerprint' => self::gitNotePrint($head, 'main'), 'note_owed_since' => $owedAt], context: 'premise: ');

        $aside = $this->builder->root().'/aside.git';
        rename($dir.'/.git', $aside);
        $plainAt = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        $this->scanAt($plainAt, $id);
        $this->assertSame('plain', $this->projectRow($id)['kind'], 'premise: the scan sees a plain directory');
        $this->assertPlainStartingPoint($id, self::plainFiles($dir, ['README.md', 'src/a.php']), $plainAt, context: 'without .git: ');
        $this->assertNoteColumns($id, ['note_hour_from' => null], context: 'without .git: ');

        rename($aside, $dir.'/.git');
        $gitAt = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        $this->scanAt($gitAt, $id);
        $this->assertSame('git', $this->projectRow($id)['kind'], 'premise: the scan sees a repository again');
        $this->assertGitStartingPoint($id, self::gitNotePrint($head, 'main'), $head, 'main', false, 0, $gitAt, context: '.git restored: ');
        $this->assertNoteColumns($id, ['note_hour_from' => null], context: '.git restored: ');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no note for a kind change');
    }

    #[Test]
    public function a_moved_project_starts_with_no_starting_point_on_the_new_node_and_sets_one_at_its_first_check(): void
    {
        $owner = $this->makeUser();
        $this->asNode(self::NODE_A);
        $dirA = $this->builder->plainDir('on-a');
        file_put_contents($dirA.'/a.txt', "a\n");
        $id = $this->addRepo($this->builder, $dirA, $owner);
        $this->assertPlainStartingPoint($id, self::plainFiles($dirA, ['a.txt']), Carbon::now('UTC'), self::NODE_A, 'on A: ');

        $dirB = $this->builder->repo('on-b');
        $headB = $this->builder->head($dirB);
        $movedAt = Carbon::now('UTC')->addMinutes(5)->startOfSecond();
        Carbon::setTestNow($movedAt);
        $this->asNode(self::NODE_B);
        $move = $this->actingAs($owner)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB]);
        $move->assertStatus(202, $move->getContent());

        $expected = array_fill_keys(self::NOTE_COLUMNS, null);
        $expected['note_base_detached'] = false;
        $expected['note_hour_from'] = $movedAt;
        $this->assertNoteColumns($id, $expected, self::NODE_B, 'B\'s new row: ');

        $checkedAt = $movedAt->copy()->addMinutes(2);
        Carbon::setTestNow($checkedAt);
        $this->workQueueOnce(); // the move's check, on B
        $this->assertNotNull($this->locationRow($id, self::NODE_B)['last_checked_at'], 'premise: B checked it');
        $this->assertGitStartingPoint($id, self::gitNotePrint($headB, 'main'), $headB, 'main', false, 0, $checkedAt, self::NODE_B, 'B\'s first check: ');
        $this->assertNoteColumns($id, ['note_hour_from' => $checkedAt], self::NODE_B, 'B\'s first check: ');

        // B's later checks keep the anchor where the first check put it.
        $laterAt = $checkedAt->copy()->addMinutes(16);
        Carbon::setTestNow($laterAt);
        $this->runScan();
        $this->assertSame($laterAt->toDateTimeString(), Carbon::parse($this->locationRow($id, self::NODE_B)['last_checked_at'])->toDateTimeString(), 'premise: B checked it again');
        $this->assertNoteColumns($id, ['note_hour_from' => $checkedAt, 'note_owed_since' => null], self::NODE_B, 'B\'s later check: ');

        // A's next sweep drops its leftover row.
        $this->asNode(self::NODE_A);
        $this->runScan();
        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s row is gone');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no note for a move');
    }

    #[Test]
    public function git_removed_while_a_note_is_on_its_way_makes_no_request_is_not_counted_and_starts_again_from_the_plain_directory(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('Never asked.')]);
        $dir = $this->builder->repo('switching');
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $s);
        $this->builder->commit($dir, 'Add the parser', ['src/parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed');
        $ledger = $this->ledgerRows();

        $this->assertSame('queued', $this->describe(), 'premise: the run starts');
        $aside = $this->builder->root().'/aside.git';
        rename($dir.'/.git', $aside);
        $gatheredAt = Carbon::now('UTC');
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();

        $this->assertSame([], self::noteRequests($s), 'no change-note request');
        $this->assertSame($ledger, $this->ledgerRows(), 'nothing counted');
        $this->assertSame(0, (int) $this->lane()['run_sent'], 'nothing sent in the run');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note for the switch');
        $this->assertPlainStartingPoint($id, self::plainFiles($dir, ['README.md', 'src/parser.php']), $gatheredAt, context: 'after the rebase: ');
        $this->assertNoteColumns($id, ['note_attempt_id' => null, 'note_failed_at' => null, 'note_reason' => null], context: 'after the rebase: ');

        // The next check sees the plain directory: nothing owed, no note.
        $this->scanAt(null, $id);
        $this->assertSame('plain', $this->projectRow($id)['kind'], 'premise: the scan sees a plain directory');
        $this->assertNoteColumns($id, ['note_owed_since' => null, 'note_base_kind' => 'plain'], context: 'next check: ');
        $this->describeAndWork();
        $this->assertSame([], self::noteRequests($s), 'still no change-note request');
    }

    #[Test]
    public function a_moved_project_keeps_its_notes_and_its_new_node_notes_nothing_within_an_hour_of_its_first_check(): void
    {
        [$owner, $sa, $sb, $id, $dirB, $noteA, $firstCheck] = $this->notedOnAThenMovedToB(forgetTheNote: false);

        $shown = $this->shownProject($id, $owner);
        $this->assertTrue($shown['held_here'], 'premise: B holds it');
        $this->assertSame($noteA['id'], $shown['latest_change_note']['id'] ?? null, 'B shows the note A wrote');
        $this->assertSame([$noteA['id']], array_column($this->changeNotesOf($id, $owner)['data'], 'id'), 'and lists it');

        $this->assertNoteOnlyAfterTheHour($owner, $sa, $sb, $id, $dirB, $firstCheck, Carbon::parse($noteA['written_at'], 'UTC'));
        $notes = $this->notesOf($id);
        $this->assertCount(2, $notes, 'A\'s note and B\'s');
        $this->assertSame($noteA['id'], $notes[0]['id'], 'A\'s note is kept');
    }

    #[Test]
    public function a_note_from_the_old_node_that_has_not_arrived_still_keeps_the_new_node_from_noting_within_the_hour(): void
    {
        [$owner, $sa, $sb, $id, $dirB, $noteA, $firstCheck] = $this->notedOnAThenMovedToB(forgetTheNote: true);
        $this->assertNull($this->shownProject($id, $owner)['latest_change_note'], 'premise: B has not received A\'s note');

        $this->assertNoteOnlyAfterTheHour($owner, $sa, $sb, $id, $dirB, $firstCheck, null);
        $noteB = $this->notesOf($id)[0];
        $this->assertGreaterThan(
            3600,
            Carbon::parse($noteA['written_at'], 'UTC')->diffInSeconds(Carbon::parse($noteB['written_at'], 'UTC')),
            'B\'s note is more than an hour after the note A wrote before the move'
        );
    }

    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> the ledger rows, in a stable order */
    private function ledgerRows(): array
    {
        return \Illuminate\Support\Facades\DB::table('project_portfolio_description_requests')
            ->orderBy('attempt_id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /**
     * On node A: a repository described, changed and noted (A's stand-in,
     * model-one); ten minutes after the note it is moved to node B (another
     * repository with the same README, B's stand-in, model-b) through the
     * real move path, and B's check runs two minutes later. With
     * $forgetTheNote, B has never received A's note (it is taken out of the
     * shared test database, standing for B's).
     *
     * @return array{0: User, 1: ModelStandIn, 2: ModelStandIn, 3: string, 4: string, 5: array<string, mixed>, 6: Carbon}
     */
    private function notedOnAThenMovedToB(bool $forgetTheNote): array
    {
        $owner = $this->makeUser();
        $sb = $this->standIn();
        $serverB = $sb->register('SB', ['model-b']);
        $sb->answer(ModelStandIn::ok('Noted on B.'));
        $this->asNode(self::NODE_B);
        $this->chooseModel($serverB, 'model-b');
        $this->asNode(self::NODE_A);
        [$sa] = $this->chosenStandIn([ModelStandIn::ok('Described on A.'), ModelStandIn::ok('Noted on A.')]);

        $dirA = $this->builder->repo('on-a');
        $id = $this->addRepo($this->builder, $dirA, $owner);
        $this->describedFirst($id, $sa);
        $this->builder->commit($dirA, 'Change on A', ['a.txt' => "a\n"]);
        $this->assertSame('queued', $this->scanAndNote($id), 'premise: A notes the change');
        $this->oneNoteRequest($sa, 0, 'A: ');
        $noteA = $this->notesOf($id)[0];
        if ($forgetTheNote) {
            \Illuminate\Support\Facades\DB::table('project_portfolio_change_notes')->where('id', $noteA['id'])->delete();
        }

        $dirB = $this->builder->repo('on-b');
        $movedAt = Carbon::parse($noteA['written_at'], 'UTC')->addMinutes(10);
        Carbon::setTestNow($movedAt);
        $this->asNode(self::NODE_B);
        $this->actingAs($owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->assertStatus(202);
        $firstCheck = $movedAt->copy()->addMinutes(2);
        Carbon::setTestNow($firstCheck);
        $this->workQueueOnce();
        $this->assertNoteColumns($id, ['note_hour_from' => $firstCheck, 'note_owed_since' => null], self::NODE_B, 'B\'s first check: ');
        $this->assertNotNull($this->noteColumns($id, self::NODE_B)['note_base_fingerprint'], 'premise: B\'s first check set a starting point');

        return [$owner, $sa, $sb, $id, $dirB, $noteA, $firstCheck];
    }

    /**
     * On node B: a sweep right after the first check (no note for the
     * move), then a commit, then every minute a scan, a describe sweep and
     * the queue: no change-note request until an hour after B's first
     * check (and $noteAAt, when given), then exactly one, to B's server
     * with B's model, counted on B; A's server is asked nothing more.
     */
    private function assertNoteOnlyAfterTheHour(User $owner, ModelStandIn $sa, ModelStandIn $sb, string $id, string $dirB, Carbon $firstCheck, ?Carbon $noteAAt): void
    {
        $this->describeAndWork();
        $this->assertSame([], self::noteRequests($sb), 'no note for the move');
        $aRequests = count($sa->requests());
        $ledgerA = \Illuminate\Support\Facades\DB::table('project_portfolio_description_requests')->where('node_id', self::NODE_A)->count();

        $head = $this->builder->commit($dirB, 'Change on B', ['b.txt' => "b\n"]);
        $hourAfter = $firstCheck->copy()->addHour();
        $askedAt = null;
        for ($minute = 1; $minute <= 80 && $askedAt === null; $minute++) {
            Carbon::setTestNow($firstCheck->copy()->addMinutes($minute));
            $this->runScan();
            $this->describeAndWork();
            if (self::noteRequests($sb) !== []) {
                $askedAt = Carbon::now('UTC');
            }
        }
        $this->assertNotNull($askedAt, 'B notes the change once the hour has passed');
        $this->assertTrue($askedAt->greaterThanOrEqualTo($hourAfter), "no request on B within an hour of its first check (asked at {$askedAt})");
        if ($noteAAt !== null) {
            $this->assertTrue($askedAt->greaterThanOrEqualTo($noteAAt->copy()->addHour()), 'nor within an hour of A\'s last note');
        }
        $this->assertTrue($askedAt->lessThanOrEqualTo($hourAfter->copy()->addMinutes(16)), "and not much later (asked at {$askedAt})");

        $text = $this->oneNoteRequest($sb, 0, 'B: ');
        $this->assertSame('model-b', self::noteRequests($sb)[0]['model'], 'B asks with its own model');
        $this->assertStringContainsString('Change on B', $text);
        $this->assertCount($aRequests, $sa->requests(), 'A\'s server is asked nothing more');
        $noteB = $this->notesOf($id)[count($this->notesOf($id)) - 1];
        $this->assertSame('Noted on B.', $noteB['text']);
        $this->assertSame('model-b', $noteB['model']);
        $counted = \Illuminate\Support\Facades\DB::table('project_portfolio_description_requests')->where('project_id', $id)->where('work', 'note')->where('node_id', self::NODE_B)->count();
        $this->assertSame(1, $counted, 'the note is counted on B');
        $this->assertSame($ledgerA, \Illuminate\Support\Facades\DB::table('project_portfolio_description_requests')->where('node_id', self::NODE_A)->count(), 'nothing more counted on A');
        $this->assertNoteColumns($id, ['note_base_head_oid' => $head, 'note_owed_since' => null], self::NODE_B, 'after B\'s note: ');
    }
}
