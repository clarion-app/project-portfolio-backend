<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * The model's answer to a change-note request, as stored and shown: markup
 * and links kept as plain text, reasoning blocks removed, a long answer cut
 * to 600 characters and stored. An answer of reasoning only, or of no
 * content, writes no note: the project keeps its starting point and shows
 * why, with a fixed sentence. Each answer comes from a real stand-in
 * through the real run.
 */
class AnswerTest extends TestCase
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
    public function markup_and_links_are_stored_and_returned_literally(): void
    {
        $answer = '<script>alert(1)</script> [x](javascript:alert(1))';

        $id = $this->notedWith(ModelStandIn::ok($answer));

        $this->assertStoredAndShown($id, $answer);
    }

    #[Test]
    public function a_reasoning_block_is_removed_and_the_final_text_kept(): void
    {
        $id = $this->notedWith(ModelStandIn::ok("<think>Look at the subjects.\nA parser.</think>final"));

        $this->assertStoredAndShown($id, 'final');
    }

    #[Test]
    public function a_long_answer_is_cut_to_600_characters_and_stored(): void
    {
        $sentences = [];
        for ($i = 0; $i < 5; $i++) {
            $sentences[] = str_repeat('𝄞', 179).'.';
        }
        $answer = implode('', $sentences);
        $this->assertSame(900, mb_strlen($answer), 'premise: five sentences of 900 characters');

        $id = $this->notedWith(ModelStandIn::ok($answer));

        $this->assertStoredAndShown($id, mb_substr($answer, 0, 600));
    }

    #[Test]
    public function an_answer_of_reasoning_only_writes_no_note_and_says_why(): void
    {
        [$id, $standIn, $server, $before] = $this->changedWith(ModelStandIn::think('Only thinking, no answer.'));

        $this->assertUnnoted($id, $before, "The model's answer had no usable text.", $standIn, $server);
    }

    #[Test]
    public function an_empty_answer_writes_no_note_and_says_why_in_llm_clients_sentence(): void
    {
        [$id, $standIn, $server, $before] = $this->changedWith(ModelStandIn::empty());

        $this->assertUnnoted($id, $before, "The model server's answer could not be used.", $standIn, $server);
    }

    // ------------------------------------------------------------------

    /** A described repository with a commit since, noted by a stand-in giving $answer. Returns the project id. */
    private function notedWith(array $answer): string
    {
        [$id] = $this->changedWith($answer);

        $this->assertCount(1, $this->notesOf($id), 'one note');

        return $id;
    }

    /**
     * A described repository with a commit since, whose note request the
     * stand-in answers with $answer.
     *
     * @return array{0: string, 1: ModelStandIn, 2: Server, 3: array<string, mixed>} the project, the stand-in, its server and the note columns before the run
     */
    private function changedWith(array $answer): array
    {
        [$standIn, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), $answer]);
        $dir = $this->builder->repo('answers');
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $standIn);

        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);
        $before = $this->noteColumns($id);
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();
        $this->oneNoteRequest($standIn);

        return [$id, $standIn, $server, $before];
    }

    private function assertStoredAndShown(string $id, string $text): void
    {
        $this->assertSame($text, $this->notesOf($id)[0]['text'], 'stored as given');
        $this->assertSame($text, $this->shownProject($id)['latest_change_note']['text'] ?? null, 'shown as stored');
        $this->assertSame($text, $this->changeNotesOf($id)['data'][0]['text'] ?? null, 'listed as stored');
    }

    /** @param array<string, mixed> $before */
    private function assertUnnoted(string $id, array $before, string $sentence, ModelStandIn $standIn, Server $server): void
    {
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note');
        $after = $this->noteColumns($id);
        foreach (['note_base_kind', 'note_base_fingerprint', 'note_base_head_oid', 'note_base_branch', 'note_base_detached', 'note_base_uncommitted_count', 'note_base_at', 'note_seen_fingerprint', 'note_owed_since'] as $column) {
            $this->assertSame($before[$column], $after[$column], "the starting point is unchanged: {$column}");
        }
        $this->assertSame($sentence, $after['note_reason']);
        $this->assertNotNull($after['note_failed_at']);
        $this->assertNull($after['note_attempt_id'], 'the attempt is released');
        $this->assertSecretFree($sentence, $standIn, $server);
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'the request was sent, so it counts');

        $shown = $this->shownProject($id);
        $this->assertNull($shown['latest_change_note']);
        $this->assertTrue($shown['summary_pending'], 'the note is still owed');
        $this->assertSame(['code' => 'last_failed', 'message' => $sentence], $shown['summary_pending_reason']);
    }
}
