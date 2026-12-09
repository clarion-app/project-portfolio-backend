<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\MultiChain\Facades\MultiChain;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * A change note on the bridge (recording bridge): a note is published as
 * exactly one item on its own stream, carrying the note's columns as
 * scalars, its id derived from the attempt, and nothing per node, no
 * listing and nothing of the material. A failed attempt publishes nothing.
 * A publish that throws leaves no note and the starting point as it was,
 * records its sentence, ends the run as a failed save, fails no job, and
 * logs one line naming the exception's class only.
 */
class NoteBridgeTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const STREAM = 'project_portfolio_change_notes';

    private const SUBJECT_TOKEN = 'SUBJECT-TOKEN-6a1c93';

    private const NOTE = 'A parser was added.';

    /** The note's own columns, as the bridge publishes them. */
    private const NOTE_COLUMNS_PUBLISHED = [
        'id', 'user_id', 'project_id', 'text', 'written_at', 'period_start', 'period_end', 'model', 'change_kind',
    ];

    private const ALLOWED_KEYS = [
        'id', 'user_id', 'project_id', 'text', 'written_at', 'period_start', 'period_end', 'model', 'change_kind',
        'created_at', 'updated_at', 'deleted_at',
    ];

    private GitRepoBuilder $builder;

    private string $dir;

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
    public function a_note_publishes_exactly_one_item_with_the_notes_columns_only(): void
    {
        [$id, $s] = $this->changedProject(ModelStandIn::ok(self::NOTE));
        $bridge = $this->enableRecordingBridge();

        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->oneNoteRequest($s);

        $items = $this->portfolioItems($bridge);
        $this->assertCount(1, $items, 'exactly one item from this package');
        $this->assertSame(self::STREAM, $items[0]['stream']);
        $data = $items[0]['entry']['tableData'] ?? [];
        $note = $this->notesOf($id)[0];

        $attemptId = DB::table('project_portfolio_description_requests')->where('project_id', $id)->where('work', 'note')->value('attempt_id');
        $this->assertNotNull($attemptId, 'premise: the note attempt was counted');
        $this->assertSame((string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'project-portfolio/change-note/'.$attemptId), $data['id'] ?? null, "the id is derived from the attempt");
        $this->assertSame($note['id'], $data['id']);
        foreach (self::NOTE_COLUMNS_PUBLISHED as $column) {
            $this->assertArrayHasKey($column, $data, "the item carries {$column}");
            $this->assertNotNull($data[$column], "{$column} is set");
            $this->assertIsScalar($data[$column], "{$column} is a scalar");
        }
        $this->assertSame([], array_values(array_diff(array_keys($data), self::ALLOWED_KEYS)), 'nothing but the note\'s columns');
        $this->assertSame(self::NOTE, $data['text']);
        $this->assertSame($id, $data['project_id']);
        $this->assertSame((string) $this->projectRow($id)['user_id'], $data['user_id'], "the project's owner");
        $this->assertSame('model-one', $data['model']);
        $this->assertSame('commits', $data['change_kind']);
        $this->assertStringNotContainsString(self::SUBJECT_TOKEN, $bridge->allPayloadText(), 'no material in any payload');
        $this->assertStringNotContainsString($this->dir, $bridge->allPayloadText(), 'no path in any payload');
        $this->assertStringNotContainsString((string) $this->locationRow($id)['note_base_fingerprint'], $bridge->allPayloadText(), 'no per-node starting point');
    }

    #[Test]
    public function a_failed_attempt_publishes_nothing(): void
    {
        [$id, $s] = $this->changedProject(ModelStandIn::status(500));
        $bridge = $this->enableRecordingBridge();

        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');

        $this->oneNoteRequest($s);
        $this->assertNotNull($this->locationRow($id)['note_reason'], 'premise: the attempt failed');
        $this->assertSame([], $this->portfolioItems($bridge), 'nothing published');
    }

    #[Test]
    public function a_publish_that_throws_writes_no_note_and_leaves_the_starting_point(): void
    {
        [$id, $s] = $this->changedProject(ModelStandIn::ok('Never stored.'));
        $before = $this->noteColumns($id);
        $this->enableRecordingBridge();
        $failing = $this->failingBridge();

        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');

        $this->oneNoteRequest($s);
        $this->assertGreaterThan(0, $failing->attempts, 'premise: the save tried to publish');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note stored');
        $after = $this->noteColumns($id);
        foreach (['note_base_fingerprint', 'note_base_head_oid', 'note_base_at', 'note_seen_fingerprint', 'note_owed_since'] as $column) {
            $this->assertSame($before[$column], $after[$column], "the starting point is unchanged: {$column}");
        }
        $this->assertSame('The change note could not be saved.', $after['note_reason']);
        $this->assertNotNull($after['note_failed_at']);
        $this->assertNull($after['note_attempt_id']);
        $lane = $this->lane();
        $this->assertNull($lane['attempt_id'], 'the lane is released');
        $this->assertSame('save_failed', $lane['run_end_reason']);
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    #[Test]
    public function a_save_that_throws_is_logged_by_its_class_name_only(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });

        [, $s] = $this->changedProject(ModelStandIn::ok('Never stored.'));
        $this->enableRecordingBridge();
        $failing = $this->failingBridge();

        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->oneNoteRequest($s);
        $this->assertGreaterThan(0, $failing->attempts, 'premise: the save tried to publish');
        $this->assertSame('save_failed', $this->lane()['run_end_reason'], 'premise: the save failed');

        $ours = array_values(array_filter(
            $logged,
            static fn (array $entry): bool => str_starts_with($entry['message'], 'project-portfolio:'),
        ));
        $this->assertCount(1, $ours, 'the failed save leaves one log line');
        $this->assertSame('warning', $ours[0]['level']);
        $this->assertSame(['exception'], array_keys($ours[0]['context']), 'only the exception class is logged');
        $this->assertTrue(class_exists($ours[0]['context']['exception']), 'the context names an exception class');
        $this->assertStringNotContainsString('Never stored.', json_encode($ours[0]), 'nothing of the answer is logged');
        $this->assertStringNotContainsString('unreachable', json_encode($ours[0]), "nothing of the exception's message is logged");
    }

    // ------------------------------------------------------------------

    /**
     * A described repository with a commit since, seen by the scan, whose
     * note request the stand-in will answer with $answer.
     *
     * @return array{0: string, 1: ModelStandIn}
     */
    private function changedProject(array $answer): array
    {
        [$standIn] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), $answer]);
        $this->dir = $this->builder->repo('bridged');
        $id = $this->addRepo($this->builder, $this->dir);
        $this->describedFirst($id, $standIn);

        $this->builder->commit($this->dir, 'Add the parser '.self::SUBJECT_TOKEN, ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);

        return [$id, $standIn];
    }

    /** @return list<array{stream: string, key: string, entry: array|null, raw: string}> the items on this package's streams */
    private function portfolioItems(RecordingMultiChain $bridge): array
    {
        return array_values(array_filter(
            $bridge->published,
            static fn (array $item): bool => str_starts_with($item['stream'], 'project_portfolio')
        ));
    }

    /**
     * Replace the recording bridge with one whose publish to the change-note
     * stream throws, as an unreachable chain would.
     */
    private function failingBridge(): RecordingMultiChain
    {
        $failing = new class () extends RecordingMultiChain {
            public int $attempts = 0;

            public function publish($stream, $key, $value)
            {
                if ($stream === 'project_portfolio_change_notes') {
                    $this->attempts++;
                    throw new RuntimeException('the chain is unreachable');
                }

                return parent::publish($stream, $key, $value);
            }
        };
        $this->app->singleton('multichain', fn () => $failing);
        MultiChain::clearResolvedInstance('multichain');

        return $failing;
    }
}
