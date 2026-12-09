<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * Change notes of paused, missing, moved and removed projects, each state
 * reached through the paths that predate notes: pause and resume over
 * HTTP, a scan that finds the directory gone, a move to another node over
 * HTTP, a removal over HTTP, and a note from another node received through
 * the real `datastream:new-block`.
 *
 * - Paused or missing: no request, the notes stay visible, not pending;
 *   once resumed (or the directory is back) the next check decides, and
 *   one note covers everything since the last one.
 * - During a request (the action taken inside the job, after the model
 *   has answered and before the answer is recorded): a removal, a move
 *   away, a pause, a scan that marks the project missing, or a note of
 *   the project written meanwhile on another node sets the answer aside
 *   with the starting point unchanged and no failure marked; what it
 *   would have covered is covered by a later note. A setting changed
 *   meanwhile does not change the model the note is stored under, and the
 *   next request uses the new one.
 */
class ProjectStatesTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private GitRepoBuilder $builder;

    private User $owner;

    private ModelStandIn $s;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->owner = $this->makeUser();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        [$this->s, $this->server] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('The first note.')]);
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

    // ---- paused and missing -------------------------------------------

    #[Test]
    public function a_paused_project_gets_no_request_keeps_its_notes_is_not_pending_and_is_covered_by_one_note_after_its_resume(): void
    {
        [$id, $dir, $first] = $this->notedProject('paused');
        $this->owedAgain($id, $dir, 'Change before the pause');

        $pause = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause'));
        $pause->assertStatus(200);
        $this->assertFalse($pause->json('summary_pending'), 'the pause answer shows it not pending');
        $this->assertNull($pause->json('summary_pending_reason'));

        $this->assertSame('nothing', $this->describeAndWork(), 'a paused project is not a candidate');
        $this->builder->commit($dir, 'Change while paused', ['paused.txt' => "p\n"]);
        $this->scanAt();
        $this->assertSame('nothing', $this->describeAndWork(), 'nor after a scan while paused');
        $this->assertCount(1, self::noteRequests($this->s), 'no request while paused');
        $this->assertNotesShown($id, [$first['id']], 'while paused: ');
        $this->assertNotPending($id, 'while paused: ');

        $this->s->answer(ModelStandIn::ok('Covers the pause.'));
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/resume'))->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertSame('waiting', $this->shownProject($id)['summary_pending_reason']['code'] ?? null, 'pending once resumed and checked');

        $this->assertSame('queued', $this->describeAndWork());
        $text = $this->oneNoteRequest($this->s, 1, 'after the resume: ');
        $this->assertSame(['Change while paused', 'Change before the pause'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'one request covers both changes, newest first');
        $this->assertCoveredSince($id, $first, 'Covers the pause.');
    }

    #[Test]
    public function a_missing_project_gets_no_request_keeps_its_notes_is_not_pending_and_is_covered_once_its_directory_is_back(): void
    {
        [$id, $dir, $first] = $this->notedProject('missing');
        $this->owedAgain($id, $dir, 'Change before it went missing');

        rename($dir, $dir.'-gone');
        $this->scanAt(null, $id);
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'premise: the scan marked it missing');
        $this->assertSame('nothing', $this->describeAndWork(), 'a missing project is not a candidate');
        $this->builder->commit($dir.'-gone', 'Change while missing', ['missing.txt' => "m\n"]);
        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(1, self::noteRequests($this->s), 'no request while missing');
        $this->assertNotesShown($id, [$first['id']], 'while missing: ');
        $this->assertNotPending($id, 'while missing: ');

        $this->s->answer(ModelStandIn::ok('Covers the absence.'));
        rename($dir.'-gone', $dir);
        $this->scanAt(null, $id);
        $this->assertFalse((bool) $this->projectRow($id)['missing'], 'premise: found again');
        $this->assertSame('queued', $this->describeAndWork());
        $text = $this->oneNoteRequest($this->s, 1, 'once back: ');
        $this->assertSame(['Change while missing', 'Change before it went missing'], $this->sectionLines($text, 'COMMIT SUBJECTS'));
        $this->assertCoveredSince($id, $first, 'Covers the absence.');
    }

    // ---- during a request ---------------------------------------------

    #[Test]
    public function a_project_removed_during_a_request_has_its_answer_set_aside_nothing_published_after_the_deletion_and_its_notes_unreadable(): void
    {
        [$id, $dir] = $this->notedProject('removed');
        $this->owedAgain($id, $dir, 'Change before the removal');
        $this->s->answer(ModelStandIn::ok('Too late.'));
        $bridge = $this->enableRecordingBridge();

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, &$status): void {
            $status = $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$id))->status();
        });
        $this->assertSame('queued', $this->describe());
        $this->workUntilEmpty();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(204, $status, 'premise: removed over HTTP during the request');
        $this->oneNoteRequest($this->s, 1, 'premise: ');

        $this->assertCount(1, $this->notesOf($id), 'no note is stored');
        $deletion = null;
        foreach ($bridge->published as $i => $item) {
            if (($item['entry']['tableData']['id'] ?? null) === $id && ($item['entry']['tableData']['deleted_at'] ?? null) !== null) {
                $deletion = $i;
            }
        }
        $this->assertNotNull($deletion, 'premise: the removal was published');
        $this->assertSame([], array_slice($bridge->published, $deletion + 1), 'nothing is published after the deletion');
        $this->assertSame([], $bridge->payloadsFor('project_portfolio_change_notes'), 'no note is published');
        $this->assertStringNotContainsString('Too late.', $bridge->allPayloadText());
        $this->assertNull($this->locationRow($id, allowEmpty: true), 'no location row comes back');
        $this->assertNull($this->lane()['attempt_id'], 'the lane is released');
        $this->assertNotSame('save_failed', $this->lane()['run_end_reason'], 'set aside, not a failed save');
        $this->assertNoFailedJobs();

        $this->actingAs($this->owner)->getJson($this->api('/projects/'.$id.'/change-notes'))->assertStatus(404);
        $this->assertNotContains($id, array_column($this->listedProjects($this->owner)['data'], 'id'), 'its notes are not shown anywhere');
    }

    #[Test]
    public function a_project_moved_to_another_node_during_a_request_has_its_answer_set_aside(): void
    {
        [$id, $dir, $first] = $this->notedProject('moved');
        $this->owedAgain($id, $dir, 'Change before the move');
        $before = $this->noteColumns($id);
        $dirB = $this->builder->repo('moved-on-b');

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, $dirB, &$status): void {
            $this->asNode(self::NODE_B);
            $status = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->status();
            $this->asNode(self::NODE_A);
        });
        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(202, $status, 'premise: moved to B during the request');
        $this->oneNoteRequest($this->s, 1, 'premise: ');

        $this->assertSame([$first['id']], array_column($this->notesOf($id), 'id'), 'the old node\'s answer is set aside');
        $this->assertSame(self::NODE_B, $this->projectRow($id)['node_id'], 'premise: the record names B');
        $this->assertStartingPointKept($id, $before);
        $this->assertNull($this->lane()['attempt_id'], 'the lane is released');
    }

    #[Test]
    public function a_project_paused_during_a_request_keeps_its_starting_point_and_the_change_is_noted_after_its_resume(): void
    {
        [$id, $dir, $first] = $this->notedProject('paused-during');
        $this->owedAgain($id, $dir, 'Change before the pause');
        $before = $this->noteColumns($id);

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, &$status): void {
            $status = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause'))->status();
        });
        $this->assertSame('queued', $this->describe());
        $this->workUntilEmpty();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(200, $status, 'premise: paused during the request');
        $this->oneNoteRequest($this->s, 1, 'premise: ');

        $this->assertSame([$first['id']], array_column($this->notesOf($id), 'id'), 'the answer is set aside');
        $this->assertStartingPointKept($id, $before);
        $this->assertNotPending($id, 'paused: ');

        $this->s->answer(ModelStandIn::ok('Noted after the resume.'));
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/resume'))->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertSame('queued', $this->describeAndWork());
        $text = $this->oneNoteRequest($this->s, 2, 'after the resume: ');
        $this->assertSame(['Change before the pause'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the change is covered later');
        $this->assertCoveredSince($id, $first, 'Noted after the resume.');
    }

    #[Test]
    public function a_project_marked_missing_during_a_request_keeps_its_starting_point_and_the_change_is_noted_once_it_is_back(): void
    {
        [$id, $dir, $first] = $this->notedProject('missing-during');
        $this->owedAgain($id, $dir, 'Change before it went missing');
        $before = $this->noteColumns($id);
        $changedAt = Carbon::now('UTC');

        $missing = null;
        $during = $this->duringTheRequest(function () use ($id, $dir, $changedAt, &$missing): void {
            rename($dir, $dir.'-gone');
            Carbon::setTestNow($changedAt->copy()->addMinutes(16));
            $this->runScan();
            $missing = (bool) DB::table('project_portfolio_projects')->where('id', $id)->value('missing');
        });
        $this->assertSame('queued', $this->describe());
        $this->workUntilEmpty();
        $this->assertRanDuringTheRequest($during);
        $this->assertTrue($missing, 'premise: the scan marked it missing during the request');
        $this->oneNoteRequest($this->s, 1, 'premise: ');

        $this->assertSame([$first['id']], array_column($this->notesOf($id), 'id'), 'the answer is set aside');
        $this->assertStartingPointKept($id, $before);
        $this->assertNotPending($id, 'missing: ');

        $this->s->answer(ModelStandIn::ok('Noted once back.'));
        rename($dir.'-gone', $dir);
        $this->scanAt(null, $id);
        $this->assertSame('queued', $this->describeAndWork());
        $text = $this->oneNoteRequest($this->s, 2, 'once back: ');
        $this->assertSame(['Change before it went missing'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the change is covered later');
        $this->assertCoveredSince($id, $first, 'Noted once back.');
    }

    #[Test]
    public function a_note_written_on_another_node_during_a_request_sets_the_answer_aside(): void
    {
        [$id, $dir, $first] = $this->notedProject('noted-elsewhere');
        $this->owedAgain($id, $dir, 'Change noted elsewhere');
        $before = $this->noteColumns($id);
        $elsewhere = (string) Str::uuid();

        $during = $this->duringTheRequest(function () use ($id, $elsewhere): void {
            $at = Carbon::now('UTC')->toDateTimeString();
            (new ReplicatesRows($this, new RecordingMultiChain()))->applyRaw((string) json_encode([
                'tableName' => 'project_portfolio_change_notes',
                'tableData' => [
                    'id'           => $elsewhere,
                    'user_id'      => (string) $this->owner->id,
                    'project_id'   => $id,
                    'text'         => 'Written on another node.',
                    'written_at'   => $at,
                    'period_start' => $at,
                    'period_end'   => $at,
                    'model'        => 'model-elsewhere',
                    'change_kind'  => 'commits',
                    'created_at'   => $at,
                    'updated_at'   => $at,
                    'deleted_at'   => null,
                ],
            ]));
        });
        $this->assertSame('queued', $this->describe());
        $this->workUntilEmpty();
        $this->assertRanDuringTheRequest($during);
        $this->oneNoteRequest($this->s, 1, 'premise: ');

        $ids = array_column($this->notesOf($id), 'id');
        sort($ids);
        $expected = [$first['id'], $elsewhere];
        sort($expected);
        $this->assertSame($expected, $ids, 'only the note from the other node is added: at most one note an hour');
        $this->assertStartingPointKept($id, $before);
        $this->assertNotPending($id, 'within the hour of the other node\'s note: ');
    }

    #[Test]
    public function a_setting_changed_during_a_request_stores_the_note_under_the_model_asked_and_the_next_request_uses_the_new_one(): void
    {
        [$one, $dirOne] = $this->notedProject('one');
        [$two, $dirTwo] = $this->notedProject('two');
        $this->s->answer(ModelStandIn::ok('Noted again.'));
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->builder->commit($dirOne, 'Change in one', ['c.txt' => "c\n"]);
        $this->builder->commit($dirTwo, 'Change in two', ['c.txt' => "c\n"]);
        $this->scanAt(null, $one, $two);
        $requests = count(self::noteRequests($this->s));

        $status = null;
        $during = $this->duringTheRequest(function () use (&$status): void {
            $status = $this->actingAs($this->makeUser())->putJson($this->api('/settings/analysis-model'), [
                'server_id' => (string) $this->server->id,
                'model'     => 'model-two',
            ])->status();
        });
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(200, $status, 'premise: the setting changed during the first request');

        $asked = array_slice(self::noteRequests($this->s), $requests);
        $this->assertCount(2, $asked, 'both changes are noted in the run');
        $this->assertSame(['model-one', 'model-two'], array_column($asked, 'model'), 'the next request asks the new model');
        $firstName = preg_match('/^Name: (\S+)$/m', (string) self::noteSection(self::requestText($asked[0]), 'PROJECT'), $m) === 1 ? $m[1] : null;
        $this->assertContains($firstName, ['one', 'two'], 'premise: the first request names a project');
        [$firstId, $secondId] = $firstName === 'one' ? [$one, $two] : [$two, $one];
        $this->assertSame('model-one', $this->latestNote($firstId)['model'], 'stored under the model that was asked');
        $this->assertSame('model-two', $this->latestNote($secondId)['model']);
    }

    // ------------------------------------------------------------------

    /**
     * A repository of the owner's, added and checked, described by a run,
     * then changed and noted by the next: it has one note. Returns
     * [id, directory, the note row].
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function notedProject(string $name): array
    {
        $this->s->script(ModelStandIn::ok('Described.'), ModelStandIn::ok('The first note.'));
        $dir = $this->builder->repo($name);
        $id = $this->addRepo($this->builder, $dir, $this->owner);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the description run starts');
        $this->assertNotNull($this->projectRow($id)['description'], "premise: {$name} is described");

        $this->builder->commit($dir, 'First change', ['first.txt' => "f\n"]);
        $this->assertSame('queued', $this->scanAndNote($id), 'premise: the change starts a run');
        $notes = $this->notesOf($id);
        $this->assertCount(1, $notes, "premise: {$name} has one note");
        $this->assertSame('The first note.', $notes[0]['text']);

        return [$id, $dir, $notes[0]];
    }

    /** More than an hour after the first note, a commit seen by the scan: a note is owed and may be written. */
    private function owedAgain(string $id, string $dir, string $subject): void
    {
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->builder->commit($dir, $subject, [Str::slug($subject).'.txt' => "x\n"]);
        $this->scanAt(null, $id);
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed');
        $this->assertSame('waiting', $this->shownProject($id)['summary_pending_reason']['code'] ?? null, 'premise: pending');
    }

    /** The project's notes, newest first, through both readers. */
    private function assertNotesShown(string $id, array $newestFirst, string $context): void
    {
        $this->assertSame($newestFirst, array_column($this->changeNotesOf($id, $this->owner)['data'], 'id'), "{$context}the notes are listed");
        $this->assertSame($newestFirst[0], $this->shownProject($id)['latest_change_note']['id'] ?? null, "{$context}the latest note is shown");
    }

    private function assertNotPending(string $id, string $context): void
    {
        $shown = $this->shownProject($id);
        $this->assertFalse($shown['summary_pending'], "{$context}not pending");
        $this->assertNull($shown['summary_pending_reason'], "{$context}no reason");
        $listed = array_column($this->listedProjects($this->owner)['data'], null, 'id')[$id] ?? null;
        $this->assertNotNull($listed, "{$context}listed");
        $this->assertFalse($listed['summary_pending'], "{$context}not pending in the list");
    }

    /** The answer was set aside: the starting point as before, no failure marked, the attempt released. */
    private function assertStartingPointKept(string $id, array $before): void
    {
        $after = $this->noteColumns($id);
        foreach (['note_base_kind', 'note_base_fingerprint', 'note_base_head_oid', 'note_base_branch', 'note_base_at', 'note_seen_fingerprint', 'note_owed_since'] as $column) {
            $this->assertSame($before[$column], $after[$column], "the starting point is unchanged: {$column}");
        }
        $this->assertNull($after['note_attempt_id'], 'the attempt is released');
        $this->assertNull($after['note_failed_at'], 'no failure is marked');
        $this->assertNull($after['note_reason'], 'no reason is stored');
        $this->assertNotSame('save_failed', $this->lane()['run_end_reason']);
        $this->assertNoFailedJobs();
    }

    /**
     * One more note, $text, whose period starts where the first note's
     * starting point was set, and nothing owed afterwards.
     */
    private function assertCoveredSince(string $id, array $first, string $text): void
    {
        $notes = $this->notesOf($id);
        $this->assertCount(2, $notes, 'one more note');
        $this->assertSame($first['id'], $notes[0]['id']);
        $this->assertSame($text, $notes[1]['text']);
        $this->assertTrue(
            Carbon::parse($first['period_end'], 'UTC')->equalTo(Carbon::parse($notes[1]['period_start'], 'UTC')),
            'it covers everything since the first note'
        );
        $this->assertNull($this->noteColumns($id)['note_owed_since'], 'nothing is owed afterwards');
        $this->assertNotesShown($id, [$notes[1]['id'], $first['id']], 'afterwards: ');
    }

    /** @return array<string, mixed> the project's newest note row */
    private function latestNote(string $id): array
    {
        $notes = $this->notesOf($id);

        return $notes[count($notes) - 1];
    }
}
