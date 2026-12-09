<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * Change notes on a node that does not hold the project, as they reach it
 * through the real `datastream:new-block`:
 *
 * - a note written on node A and received on node B is readable by its
 *   owner on B, with the same dates and period, and by nobody else; it
 *   queues nothing, counts nothing, leaves the run lane and every location
 *   row as they were, and B's describe sweep has nothing to do;
 * - a note that arrives before its project is not shown until the
 *   project arrives, and B's sweeps never mark it deleted;
 * - the project's removal, once received, hides its notes on B at once,
 *   and B's next describe sweep marks them deleted on B without
 *   publishing anything.
 *
 * Node A writes each note through the real path (scan, describe sweep,
 * queue, stand-in model) with a recording bridge, and B applies the items
 * A published. The test database is shared by both nodes, so before B
 * applies an item the rows B has not received yet are taken out of it
 * (or, for the removal, put back as B still has them).
 */
class NoteReplicationTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const NOTES_STREAM = 'project_portfolio_change_notes';

    private GitRepoBuilder $builder;

    private User $owner;

    private ModelStandIn $noteStandIn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->owner = $this->makeUser();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        try {
            $this->stopStandIns();
        } finally {
            Carbon::setTestNow();
            $this->builder->cleanup();
            parent::tearDown();
        }
    }

    #[Test]
    public function a_note_received_on_a_node_that_does_not_hold_the_project_is_its_owners_to_read_and_triggers_nothing(): void
    {
        // B's server is registered before the recording bridge is on (llm-client's servers are bridged too).
        $sb = $this->standIn();
        $serverB = $sb->register('SB', ['model-b']);
        [$id, $bridge] = $this->notedOnA('heron');
        $item = $this->onlyItem($bridge, self::NOTES_STREAM);
        $sent = $item['entry']['tableData'];

        // B has not received the note yet.
        DB::table('project_portfolio_change_notes')->where('id', $sent['id'])->delete();
        $this->asNode(self::NODE_B);
        $this->chooseModel($serverB, 'model-b');
        $this->assertFalse($this->shownProject($id, $this->owner)['held_here'], 'premise: B does not hold it');
        $this->assertNull($this->shownProject($id, $this->owner)['latest_change_note'], 'premise: no note on B yet');
        $before = $this->sideEffects();

        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(3));
        (new ReplicatesRows($this, new RecordingMultiChain()))->applyRaw($item['raw']);

        $shown = $this->shownProject($id, $this->owner)['latest_change_note'];
        $this->assertNotNull($shown, 'the owner sees the note on B');
        $this->assertSame($sent['id'], $shown['id']);
        $this->assertSame($sent['text'], $shown['text']);
        $this->assertSame($sent['model'], $shown['model']);
        $this->assertSame($sent['change_kind'], $shown['change_kind']);
        foreach (['written_at', 'period_start', 'period_end'] as $time) {
            $this->assertTrue(Carbon::parse($sent[$time], 'UTC')->equalTo(Carbon::parse($shown[$time])), "{$time} is the one A wrote");
        }
        $this->assertSame([$shown], $this->changeNotesOf($id, $this->owner)['data'], 'the notes endpoint on B shows it');

        $other = $this->makeUser();
        $this->actingAs($other)->getJson($this->api('/projects/'.$id.'/change-notes'))->assertStatus(404);
        $this->assertNotContains($id, array_column($this->listedProjects($other)['data'], 'id'), 'another user does not see it');
        $this->assertStringNotContainsString($sent['text'], (string) json_encode($this->listedProjects($other)), 'nor its text');

        $this->assertSame($before, $this->sideEffects(), 'nothing queued, counted, claimed or made due');
        $this->assertSame('nothing', $this->describeAndWork(), 'B\'s sweep has nothing to do');
        $this->assertCount(0, $sb->requests(), 'B asks no model');
        $after = $this->sideEffects();
        foreach (['jobs', 'ledger', 'locations'] as $part) {
            $this->assertSame($before[$part], $after[$part], "after B's sweep: {$part} unchanged");
        }
        $laneB = $this->lane(self::NODE_B);
        $this->assertNull($laneB['attempt_id'], 'B\'s lane has no attempt');
        $this->assertNull($laneB['queued_token'], 'B\'s lane queued nothing');
    }

    #[Test]
    public function a_note_that_arrives_before_its_project_is_shown_only_once_the_project_arrives_and_is_never_swept(): void
    {
        [$id, $bridge] = $this->notedOnA('heron');
        $note = $this->onlyItem($bridge, self::NOTES_STREAM);
        $project = $this->lastProjectItem($bridge, $id);

        // For comparison, a project B holds a removal of, with its note.
        $removed = $this->notedOnA('removed', $bridge);
        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$removed))->assertStatus(204);

        // B has received nothing of the project.
        foreach (['project_portfolio_change_notes', 'project_portfolio_locations', 'project_portfolio_note_listings'] as $table) {
            DB::table($table)->where('project_id', $id)->delete();
        }
        DB::table('project_portfolio_projects')->where('id', $id)->delete();
        $this->asNode(self::NODE_B);

        $replicas = new ReplicatesRows($this, new RecordingMultiChain());
        $replicas->applyRaw($note['raw']);
        $this->assertNotContains($id, array_column($this->listedProjects($this->owner)['data'], 'id'), 'no project to show it on');
        $this->actingAs($this->owner)->getJson($this->api('/projects/'.$id.'/change-notes'))->assertStatus(404);

        $this->describe();
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->describe();
        $this->assertNull($this->notesOf($id)[0]['deleted_at'], 'a note whose project has not arrived is not swept');
        $this->assertNotNull($this->notesOf($removed)[0]['deleted_at'], 'while the same sweeps mark a removed project\'s note deleted');

        $replicas->applyRaw($project['raw']);
        $listed = array_column($this->listedProjects($this->owner)['data'], null, 'id');
        $this->assertArrayHasKey($id, $listed, 'the project arrived');
        $this->assertSame($note['entry']['tableData']['id'], $listed[$id]['latest_change_note']['id'] ?? null, 'and shows the note that came first');
        $this->assertCount(1, $this->changeNotesOf($id, $this->owner)['data']);

        $this->describe();
        $this->assertNull($this->notesOf($id)[0]['deleted_at'], 'still not swept');
    }

    #[Test]
    public function a_received_removal_hides_the_notes_at_once_and_the_next_sweep_marks_them_deleted_locally(): void
    {
        [$id, $bridge] = $this->notedOnA('heron');
        $noteId = $this->onlyItem($bridge, self::NOTES_STREAM)['entry']['tableData']['id'];

        $bridge->reset();
        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$id))->assertStatus(204);
        $removal = $this->lastProjectItem($bridge, $id);
        $this->assertNotNull($removal['entry']['tableData']['deleted_at'] ?? null, 'premise: A published the removal');

        // B has not received the removal yet.
        DB::table('project_portfolio_projects')->where('id', $id)->update(['deleted_at' => null]);
        $this->asNode(self::NODE_B);
        $this->assertSame($noteId, $this->shownProject($id, $this->owner)['latest_change_note']['id'], 'premise: B shows the note');

        (new ReplicatesRows($this, new RecordingMultiChain()))->applyRaw($removal['raw']);
        $this->assertNotNull($this->projectRow($id)['deleted_at'], 'premise: B applied the removal');
        $this->actingAs($this->owner)->getJson($this->api('/projects/'.$id.'/change-notes'))->assertStatus(404);
        $this->assertNotContains($id, array_column($this->listedProjects($this->owner)['data'], 'id'), 'hidden at once');
        $this->assertNull($this->notesOf($id)[0]['deleted_at'], 'premise: hidden before any sweep');

        $onB = $this->enableRecordingBridge();
        $this->describe();
        $this->assertNotNull($this->notesOf($id)[0]['deleted_at'], 'B\'s next sweep marks the note deleted');
        $this->assertSame([], $onB->published, 'nothing is published');
    }

    // ------------------------------------------------------------------

    /**
     * On node A, with a recording bridge from the start: a plain project of
     * the owner's added and checked, described by a run, changed, seen by
     * the scan and noted by the next run, all through the real path.
     * Given the bridge of an earlier call, another such project on the
     * same stand-in, and only its id is returned.
     *
     * @return array{0: string, 1: RecordingMultiChain}|string
     */
    private function notedOnA(string $name, ?RecordingMultiChain $bridge = null): array|string
    {
        $this->asNode(self::NODE_A);
        if ($bridge === null) {
            [$standIn] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('Noted on A.')]);
            $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'premise: no note yet');
            $bridge = $this->enableRecordingBridge();
            $this->noteStandIn = $standIn;
        } else {
            $standIn = $this->noteStandIn;
            $standIn->script(ModelStandIn::ok('Described.'), ModelStandIn::ok('Noted on A.'));
            $another = true;
            Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        }
        $dir = $this->builder->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} tool.\n");
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/index.txt', "Index.\n");
        $id = $this->addAndCheck($dir, $this->owner);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the description run starts');
        $this->assertNotNull($this->projectRow($id)['description'], "premise: {$name} is described");
        $before = count(self::noteRequests($standIn));

        file_put_contents($dir.'/docs/change.txt', "Changed.\n");
        $this->assertSame('queued', $this->scanAndNote($id), 'premise: the change starts a run');
        $this->oneNoteRequest($standIn, $before);
        $this->assertCount(1, $this->notesOf($id), 'premise: A wrote one note');

        return isset($another) ? $id : [$id, $bridge];
    }

    /** @return array{stream: string, key: string, entry: array|null, raw: string} the one item published to $stream */
    private function onlyItem(RecordingMultiChain $bridge, string $stream): array
    {
        $items = array_values(array_filter($bridge->published, static fn (array $p): bool => $p['stream'] === $stream));
        $this->assertCount(1, $items, "premise: one item on {$stream}");

        return $items[0];
    }

    /** @return array{stream: string, key: string, entry: array|null, raw: string} the last project item published for $id */
    private function lastProjectItem(RecordingMultiChain $bridge, string $id): array
    {
        $last = null;
        foreach ($bridge->published as $p) {
            if (($p['entry']['tableName'] ?? null) === 'project_portfolio_projects' && ($p['entry']['tableData']['id'] ?? null) === $id) {
                $last = $p;
            }
        }
        $this->assertNotNull($last, 'premise: the project was published');

        return $last;
    }

    /** @return array<string, mixed> what a received note must not change: the queue, the ledger, the lanes and every location row */
    private function sideEffects(): array
    {
        $rows = static fn (string $table): array => DB::table($table)->get()->map(fn ($row) => (array) $row)->all();

        return [
            'jobs'      => $rows('jobs'),
            'ledger'    => $rows('project_portfolio_description_requests'),
            'lanes'     => $rows('project_portfolio_describe_lanes'),
            'locations' => $rows('project_portfolio_locations'),
        ];
    }
}
