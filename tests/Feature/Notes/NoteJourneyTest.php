<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * The first change note, end to end: a repository added over HTTP and
 * checked by its queued check, the analysis model saved over HTTP, a
 * commit, the next `project-portfolio:scan`, the describe sweep and the
 * job through the database queue, llm-client's real request to a stand-in.
 *
 * The first check sets the starting point and asks for nothing. After the
 * commit exactly one request reaches the chosen server and model, with no
 * tools, the fixed instructions, and only the allowed material: the
 * project's name, the period, the commit's subject and line counts, the
 * uncommitted names. Never the directory's path, a file's content, a diff
 * body line or a secret. The note is shown by both project endpoints and
 * the change-notes listing with its dates, model and kind; the usage is
 * recorded for the owner with no conversation; the starting point moves to
 * what was read; a later run asks for nothing more.
 */
class NoteJourneyTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const ENV_TOKEN = 'ENV-TOKEN-9b1f27';

    private const BODY_TOKEN = 'PARSER-BODY-TOKEN-c41d08';

    private const TODO_TOKEN = 'TODO-CONTENT-TOKEN-77e3a2';

    private const SUBJECT = 'Add the spectrogram parser';

    private const DESCRIPTION = 'A tool for cataloguing birdsong recordings.';

    private const NOTE = 'A spectrogram parser was added.';

    /** The keys of a change note, exactly as the API answers them. */
    private const NOTE_KEYS = ['id', 'text', 'written_at', 'period_start', 'period_end', 'model', 'change_kind'];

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
    public function a_commit_produces_one_dated_note_from_the_allowed_material_only(): void
    {
        $owner = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok(self::DESCRIPTION), ModelStandIn::ok(self::NOTE)], 'model-m', ['model-m', 'model-n']);
        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $owner->id);

        $dir = $this->builder->repo('finch-notes', 'README.md', "The finch notes tool.\n");
        file_put_contents($dir.'/.env', 'APP_KEY='.self::ENV_TOKEN."\n");
        $base = $this->builder->head($dir);

        $firstCheck = Carbon::now('UTC')->startOfSecond();
        $id = $this->addRepo($this->builder, $dir, $owner);
        $this->assertNoteColumns($id, ['note_base_head_oid' => $base, 'note_owed_since' => null], context: 'premise, first check: ');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'the first check writes no note');

        $this->describedFirst($id, $s);
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note without a change');
        $requestsBefore = count($s->requests());

        $head = $this->builder->commit($dir, self::SUBJECT, ['src/parser.php' => '<?php // '.self::BODY_TOKEN."\n"]);
        // Written after the commit (which adds every file), so it is uncommitted when the material is read.
        file_put_contents($dir.'/todo.txt', self::TODO_TOKEN."\n");
        $this->scanAt(Carbon::now('UTC')->addMinutes(15)->startOfSecond(), $id);
        $gatherAt = Carbon::now('UTC')->addMinute()->startOfSecond();
        Carbon::setTestNow($gatherAt);
        $this->assertSame('queued', $this->describe(), 'a change starts a run');
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();

        // Exactly one request, to the chosen server and model, with no tools.
        $requests = $s->requests();
        $this->assertCount($requestsBefore + 1, $requests, 'exactly one more request');
        $request = $requests[$requestsBefore];
        $this->assertSame('model-m', $request['model'], 'for the chosen model');
        $this->assertFalse($request['has_tools'], 'no tools');
        $this->assertSame('system', $request['messages'][0]['role'] ?? null);
        $this->assertSame(self::NOTE_INSTRUCTIONS, $request['messages'][0]['content'] ?? null, 'the fixed note instructions');
        $this->assertSame([], $decoy->requests(), 'the decoy assigned to every role is never contacted');

        // Only the allowed material.
        $text = self::requestText($request);
        $this->assertStringContainsString('finch-notes', (string) self::noteSection($text, 'PROJECT'), 'the project name');
        $this->assertStringContainsString($firstCheck->format('Y-m-d\TH:i:s'), (string) self::noteSection($text, 'PERIOD'), 'the period starts at the first check');
        $this->assertStringContainsString($gatherAt->format('Y-m-d\TH:i:s'), (string) self::noteSection($text, 'PERIOD'), 'the period ends when the material was read');
        $this->assertSame([self::SUBJECT], $this->sectionLines($text, 'COMMIT SUBJECTS'), "the commit's subject, and only it");
        $this->assertContains('+1 -0 src/parser.php', $this->sectionLines($text, 'DIFF STATISTICS'), "the commit's line counts");
        $this->assertContains('new todo.txt', $this->sectionLines($text, 'UNCOMMITTED FILES'), 'the uncommitted names');
        foreach ([$dir, $this->builder->root(), self::ENV_TOKEN, self::BODY_TOKEN, self::TODO_TOKEN, '.env', 'The finch notes tool.', $id, (string) $owner->id, self::NODE_A] as $withheld) {
            $this->assertStringNotContainsString($withheld, $text, "the request never carries {$withheld}");
        }

        // The note, through both project endpoints and the listing.
        $notes = $this->notesOf($id);
        $this->assertCount(1, $notes, 'one note');
        $shown = $this->shownProject($id);
        $note = $shown['latest_change_note'] ?? null;
        $this->assertIsArray($note, 'GET /projects/{id} shows the latest change note');
        $this->assertSame(self::NOTE_KEYS, array_keys($note), 'exactly the API keys, in order');
        $this->assertSame($notes[0]['id'], $note['id']);
        $this->assertSame(self::NOTE, $note['text']);
        $this->assertSame('model-m', $note['model']);
        $this->assertSame('commits', $note['change_kind']);
        $this->assertTrue($gatherAt->equalTo(Carbon::parse($note['written_at'])), 'written when the job recorded it');
        $this->assertTrue($firstCheck->equalTo(Carbon::parse($note['period_start'])), 'the period starts at the first check');
        $this->assertTrue($gatherAt->equalTo(Carbon::parse($note['period_end'])), 'the period ends when the material was read');

        $listed = collect($this->listedProjects($owner)['data'])->firstWhere('id', $id);
        $this->assertSame($note, $listed['latest_change_note'] ?? null, 'GET /projects shows the same note');
        $page = $this->changeNotesOf($id);
        $this->assertSame([$note], $page['data'] ?? null, 'the listing shows the note');
        $this->assertArrayHasKey('next_cursor', $page['meta'] ?? [], 'the listing has a next cursor key');
        $this->assertNull($page['meta']['next_cursor'], 'one page');
        $this->assertFalse($shown['summary_pending'], 'nothing is pending once the note is written');

        // One usage record per request, all for the owner, with no conversation.
        $usage = DB::table('usage_records')->get();
        $this->assertCount(2, $usage, 'the description and the note: one usage record each');
        foreach ($usage as $record) {
            $this->assertSame((string) $owner->id, (string) $record->user_id, "for the project's owner");
            $this->assertSame('project-portfolio', $record->source);
            $this->assertSame((string) $server->id, (string) $record->server_id);
            $this->assertSame('model-m', $record->model);
            $this->assertNull($record->conversation_id, 'no conversation');
        }

        // The starting point is what was read; nothing more is owed.
        $this->assertGitStartingPoint($id, self::gitNotePrint($head, 'main', ['todo.txt' => 'new']), $head, 'main', false, 1, $gatherAt, context: 'after the note: ');
        $this->assertNoteColumns($id, ['note_attempt_id' => null, 'note_failed_at' => null, 'note_reason' => null]);

        Carbon::setTestNow($gatherAt->copy()->addMinutes(2));
        $this->assertSame('nothing', $this->describeAndWork(), 'a noted change is not noted again');
        $this->assertCount($requestsBefore + 1, $s->requests(), 'no further request');
        $this->assertCount(1, $this->notesOf($id));
    }
}
