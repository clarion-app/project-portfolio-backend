<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * The describe sweep's two clean-ups, run before it starts a run:
 *
 * - the change notes of a removed (trashed) project are marked deleted on
 *   this node only, at most 500 per sweep, with nothing published; the
 *   notes of a project this node has not received yet (absent, not
 *   trashed) are left alone, because a note can arrive before its project;
 * - this node's plain starting listings whose location row is gone are
 *   deleted, at most 500 per sweep; a listing whose location row is there
 *   is kept.
 *
 * A failure in either is logged by its class name only, and the other
 * clean-up and the run still happen.
 *
 * Driven through `project-portfolio:describe`. The removals are real
 * (`DELETE /projects/{id}` over HTTP), the first note of each project is
 * written by a real run, and notes received from other nodes arrive
 * through the real `datastream:new-block`; the hundreds of further rows
 * a bound needs are copies of those real rows, written straight to the
 * tables as a peer's replication would leave them.
 */
class NoteSweepTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const BOUND = 500;

    private GitRepoBuilder $builder;

    private User $owner;

    private ModelStandIn $standIn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->owner = $this->makeUser();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        [$this->standIn] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('Noted.')]);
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
    public function the_notes_of_a_removed_project_are_marked_deleted_locally_at_most_500_a_sweep_and_nothing_is_published(): void
    {
        $removed = $this->notedProject('removed');
        $kept = $this->notedProject('kept');
        $copies = $this->copiesOfNote($removed, self::BOUND + 5);
        $this->assertCount(self::BOUND + 6, $this->notesOf($removed), 'premise: the removed project has 506 notes');

        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$removed))->assertStatus(204);
        $this->assertNotNull($this->projectRow($removed)['deleted_at'], 'premise: removed');

        $bridge = $this->enableRecordingBridge();
        $this->describe();
        $this->assertSame(self::BOUND, $this->deletedNotes($removed), 'the first sweep marks 500 of its notes deleted');
        $this->describe();
        $this->assertSame(self::BOUND + 6, $this->deletedNotes($removed), 'the next sweep marks the rest');
        $this->assertSame(0, $this->deletedNotes($kept), 'a live project\'s note is untouched');

        $this->assertSame([], $bridge->payloadsFor('project_portfolio_change_notes'), 'nothing is published for the deletions');
        $this->assertSame([], $bridge->published, 'nothing at all is published by the sweeps');
        $this->assertNotSame([], $copies, 'premise: copies were made');
        foreach ($this->notesOf($removed) as $note) {
            $this->assertNotNull($note['deleted_at'], 'every note of the removed project is marked deleted');
            $this->assertSame('Noted.', $note['text'], 'the note itself is not otherwise changed');
        }
    }

    #[Test]
    public function the_notes_of_a_project_not_received_yet_are_never_swept(): void
    {
        $absent = (string) Str::uuid();
        $this->assertNull($this->projectRow($absent, allowEmpty: true), 'premise: no such project here');
        $live = $this->notedProject('live');
        $template = $this->notesOf($live)[0];
        foreach ([1, 2, 3] as $n) {
            $this->replicatedNote($template, ['id' => (string) Str::uuid(), 'project_id' => $absent, 'user_id' => (string) $this->owner->id]);
        }
        $this->assertCount(3, $this->notesOf($absent), 'premise: three notes arrived before their project');
        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$live))->assertStatus(204);

        $this->describe();
        $this->describe();

        foreach ($this->notesOf($absent) as $note) {
            $this->assertNull($note['deleted_at'], 'a note whose project has not arrived is not swept');
        }
        $this->assertSame(1, $this->deletedNotes($live), 'while the same sweeps do sweep a removed project\'s note');
    }

    #[Test]
    public function listings_with_no_location_row_are_deleted_at_most_500_a_sweep_and_one_with_a_row_is_kept(): void
    {
        $removed = $this->notedProject('removed-plain');
        $keptId = $this->notedProject('kept-plain');
        $this->assertNotNull($this->noteListing($removed), 'premise: the plain project has a listing');

        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$removed))->assertStatus(204);
        $this->assertNull($this->locationRow($removed, allowEmpty: true), 'premise: the removal deleted the location row');
        $this->assertNotNull($this->noteListing($removed, allowEmpty: true), 'premise: the listing outlived its row');
        $this->copiesOfListing($removed, self::BOUND + 5);
        $this->assertSame(self::BOUND + 6, $this->orphanListings(), 'premise: 506 listings without a location row');

        $this->describe();
        $this->assertSame(6, $this->orphanListings(), 'the first sweep deletes 500');
        $this->describe();
        $this->assertSame(0, $this->orphanListings(), 'the next sweep deletes the rest');
        $this->assertNotNull($this->noteListing($keptId, allowEmpty: true), 'a listing whose location row is there is kept');
    }

    /** @return array<string, array{0: string}> */
    public static function failingCleanUps(): array
    {
        return [
            'the notes clean-up throws'    => ['notes'],
            'the listings clean-up throws' => ['listings'],
        ];
    }

    #[Test]
    #[DataProvider('failingCleanUps')]
    public function a_clean_up_that_throws_is_logged_by_its_class_name_and_the_rest_of_the_sweep_runs(string $failing): void
    {
        $removed = $this->notedProject('removed');
        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$removed))->assertStatus(204);
        $this->assertSame(1, $this->orphanListings(), 'premise: one listing without a location row');
        $this->addAndCheck($this->plainProject('never-described'), $this->owner);

        $refusal = 'REFUSED-BY-TRIGGER-7c1e';
        if ($failing === 'notes') {
            DB::unprepared("CREATE TRIGGER refuse_note_updates BEFORE UPDATE ON project_portfolio_change_notes BEGIN SELECT RAISE(ABORT, '{$refusal}'); END");
        } else {
            DB::unprepared("CREATE TRIGGER refuse_listing_deletes BEFORE DELETE ON project_portfolio_note_listings BEGIN SELECT RAISE(ABORT, '{$refusal}'); END");
        }

        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });

        $outcome = $this->describe();

        $ours = array_values(array_filter($logged, static fn (array $e): bool => str_starts_with($e['message'], 'project-portfolio:')));
        $this->assertCount(1, $ours, 'the failed clean-up leaves one log line');
        $this->assertSame('warning', $ours[0]['level']);
        $this->assertSame(['exception' => QueryException::class], $ours[0]['context'], 'only the exception\'s class is logged');
        $this->assertStringNotContainsString($refusal, json_encode($ours[0]), 'nothing of the exception\'s message is logged');

        $this->assertSame('queued', $outcome, 'the run still starts');
        if ($failing === 'notes') {
            $this->assertSame(0, $this->deletedNotes($removed), 'premise: the notes clean-up failed');
            $this->assertSame(0, $this->orphanListings(), 'the listings clean-up still ran');
        } else {
            $this->assertSame(1, $this->orphanListings(), 'premise: the listings clean-up failed');
            $this->assertSame(1, $this->deletedNotes($removed), 'the notes clean-up still ran');
        }
    }

    // ------------------------------------------------------------------

    /** A plain directory with a README marker and a docs/ folder. */
    private function plainProject(string $name): string
    {
        $dir = $this->builder->plainDir($name);
        file_put_contents($dir.'/README.md', "Marker {$name}.\n");
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/index.txt', "Index.\n");

        return $dir;
    }

    /**
     * A plain project of the owner's, added and checked, described by a
     * run, then changed and seen by the scan, and noted by the next run:
     * it has exactly one change note, written by the real path.
     */
    private function notedProject(string $name): string
    {
        $this->standIn->script(ModelStandIn::ok('Described.'), ModelStandIn::ok('Noted.'));
        $dir = $this->plainProject($name);
        $id = $this->addAndCheck($dir, $this->owner);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the description run starts');
        $this->assertNotNull($this->projectRow($id)['description'], "premise: {$name} is described");

        file_put_contents($dir.'/docs/change.txt', "Changed.\n");
        $this->assertSame('queued', $this->scanAndNote($id), 'premise: the change starts a run');
        $this->assertCount(1, $this->notesOf($id), "premise: {$name} has one note");
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());

        return $id;
    }

    /**
     * $count copies of $projectId's note with new ids, as a peer's
     * replication leaves them.
     *
     * @return list<string> their ids
     */
    private function copiesOfNote(string $projectId, int $count): array
    {
        $template = $this->notesOf($projectId)[0];
        $ids = [];
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $id = (string) Str::uuid();
            $rows[] = ['id' => $id] + $template;
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('project_portfolio_change_notes')->insert($chunk);
        }

        return $ids;
    }

    /** $count copies of $projectId's listing for other projects, none with a location row. */
    private function copiesOfListing(string $projectId, int $count): void
    {
        $template = $this->noteListing($projectId);
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['project_id' => (string) Str::uuid()] + $template;
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('project_portfolio_note_listings')->insert($chunk);
        }
    }

    /**
     * Apply a note item made from $template with $overrides through the
     * real `datastream:new-block`.
     *
     * @param array<string, mixed> $template
     * @param array<string, mixed> $overrides
     */
    private function replicatedNote(array $template, array $overrides): void
    {
        $data = $overrides + $template;
        $raw = (string) json_encode(['tableName' => 'project_portfolio_change_notes', 'tableData' => $data]);
        (new ReplicatesRows($this, new RecordingMultiChain()))->applyRaw($raw);
    }

    private function deletedNotes(string $projectId): int
    {
        return DB::table('project_portfolio_change_notes')->where('project_id', $projectId)->whereNotNull('deleted_at')->count();
    }

    /** This node's listings whose location row is gone. */
    private function orphanListings(): int
    {
        return DB::table('project_portfolio_note_listings as n')
            ->where('n.node_id', self::NODE_A)
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')->from('project_portfolio_locations as l')
                    ->whereColumn('l.node_id', 'n.node_id')
                    ->whereColumn('l.project_id', 'n.project_id');
            })
            ->count();
    }
}
