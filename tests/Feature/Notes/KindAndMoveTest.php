<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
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
}
