<?php

namespace Tests\Unit\Models;

use Carbon\Carbon;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\NoteListing;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The change-note models and the note columns of the existing per-node
 * models.
 *
 * A change note is bridged user data: UUID key, soft deletes, its own
 * stream, and only datetime casts, so what it publishes is scalars a
 * peer's raw statement can bind. Its text and model name are cut in the
 * model before saving. The plain listing, the location, the run lane and
 * the request ledger stay on their node. The location cuts its note
 * failure sentence to one line and the starting branch the way the
 * project cuts its branch.
 */
class ChangeNoteModelsTest extends TestCase
{
    // --- ChangeNote: bridged, UUID key, soft deletes, its stream ---

    #[Test]
    public function the_change_note_is_bridged_soft_deletes_and_names_its_stream(): void
    {
        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(ChangeNote::class), 'ChangeNote uses the bridge trait');
        $this->assertContains(SoftDeletes::class, class_uses_recursive(ChangeNote::class), 'ChangeNote soft-deletes');
        $this->assertSame(
            'project_portfolio_change_notes',
            (new ReflectionProperty(ChangeNote::class, 'stream'))->getValue(new ChangeNote()),
            'the stream is project_portfolio_change_notes'
        );
        $this->assertSame('project_portfolio_change_notes', (new ChangeNote())->getTable());
    }

    #[Test]
    public function the_change_note_has_a_string_uuid_key(): void
    {
        $note = new ChangeNote();

        $this->assertSame('id', $note->getKeyName());
        $this->assertSame('string', $note->getKeyType(), 'the key is a string (a UUID)');
        $this->assertFalse($note->getIncrementing(), 'the key is not auto-incremented');
    }

    #[Test]
    public function the_change_note_casts_only_its_datetimes(): void
    {
        $casts = (new ChangeNote())->getCasts();

        foreach (['written_at', 'period_start', 'period_end', 'deleted_at'] as $column) {
            $this->assertArrayHasKey($column, $casts, "cast for {$column}");
        }
        foreach ($casts as $column => $cast) {
            $this->assertStringStartsWith('datetime', (string) $cast, "{$column} is cast to a datetime, nothing else");
        }
    }

    #[Test]
    public function a_filled_note_publishes_only_scalars(): void
    {
        $note = $this->newNote();

        $this->assertInstanceOf(\DateTimeInterface::class, $note->written_at, 'written_at reads as a datetime');

        $data = $note->toArray();
        $this->assertNotEmpty($data, 'premise: the note has attributes');
        foreach ($data as $column => $value) {
            $this->assertTrue($value === null || is_scalar($value), "{$column} is published as a scalar");
        }
        foreach (['written_at', 'period_start', 'period_end'] as $column) {
            $this->assertIsString($data[$column], "{$column} is published as text");
        }
    }

    #[Test]
    public function the_note_text_is_cut_to_600_characters_on_one_line(): void
    {
        // 3,000 four-byte characters, with control characters and line breaks.
        $raw = "\x01 ".str_repeat("\u{1F600}", 1500)."\n\n\t".str_repeat("\u{1F600}", 1500)."\x7f";

        $note = $this->newNote(['text' => $raw]);

        $expected = str_repeat("\u{1F600}", 600);
        $this->assertSame($expected, $note->text, 'text is cut to 600 characters, controls removed, one line');
    }

    #[Test]
    public function the_note_model_name_is_cut_to_255_characters_on_one_line(): void
    {
        $raw = str_repeat("\u{1D11E}", 300)."\x00";

        $note = $this->newNote(['model' => $raw]);

        $this->assertSame(str_repeat("\u{1D11E}", 255), $note->model, 'model is cut to 255 characters');
        $this->assertSame('qwen 2.5 coder', $this->newNote(['model' => "  qwen   2.5\t coder "])->model, 'controls removed, whitespace collapsed and trimmed');
    }

    // --- Per-node models: none is bridged ---

    #[Test]
    public function the_listing_location_lane_and_ledger_use_no_bridge_trait(): void
    {
        foreach ([NoteListing::class, ProjectLocation::class, DescribeLane::class, DescriptionRequest::class] as $model) {
            $this->assertTrue(class_exists($model), "premise: {$model} exists");
            $this->assertNotContains(
                EloquentMultiChainBridge::class,
                class_uses_recursive($model),
                "{$model} stays on its node and must not use the bridge trait"
            );
        }
        $this->assertSame('project_portfolio_note_listings', (new NoteListing())->getTable());
    }

    // --- ProjectLocation: the note columns ---

    #[Test]
    public function the_note_failure_sentence_is_cut_to_one_line_of_255_characters(): void
    {
        $location = $this->newLocation([
            'note_reason' => "The \x1b[31mserver\n  said ".str_repeat("\u{1F600}", 400),
        ]);

        $expected = mb_substr('The [31mserver said '.str_repeat("\u{1F600}", 400), 0, 255, 'UTF-8');
        $this->assertSame($expected, $location->note_reason);
    }

    #[Test]
    public function the_starting_branch_is_cut_like_the_projects_branch(): void
    {
        // Over 300 characters: four-byte characters, control characters (a tab is one), invalid UTF-8 and runs of spaces.
        $raw = "feat/\x01\xff  two  spaces\t".str_repeat("\u{1F600}", 300);

        $location = $this->newLocation(['note_base_branch' => $raw]);
        $project = new Project(['git_branch' => $raw]);

        $expected = mb_substr('feat/  two  spaces'.str_repeat("\u{1F600}", 300), 0, 255, 'UTF-8');
        $this->assertSame($expected, $location->note_base_branch, '255 characters, controls and invalid bytes dropped, runs of spaces kept');
        $this->assertSame($project->git_branch, $location->note_base_branch, 'the same cut the scan gives git_branch');
        $this->assertNull($this->newLocation(['note_base_branch' => null])->note_base_branch, 'null stays null (detached or plain)');
    }

    #[Test]
    public function the_note_times_are_datetimes_and_detached_is_a_boolean(): void
    {
        $location = $this->newLocation([
            'note_base_at'      => '2026-12-10 10:00:00',
            'note_owed_since'   => '2026-12-10 10:01:00',
            'note_hour_from'    => '2026-12-10 10:02:00',
            'note_attempted_at' => '2026-12-10 10:03:00',
            'note_failed_at'    => '2026-12-10 10:04:00',
            'note_base_detached' => 1,
        ]);

        foreach (['note_base_at', 'note_owed_since', 'note_hour_from', 'note_attempted_at', 'note_failed_at'] as $column) {
            $this->assertInstanceOf(\DateTimeInterface::class, $location->{$column}, "{$column} is a datetime");
        }
        $this->assertSame('2026-12-10 10:02:00', $location->note_hour_from->format('Y-m-d H:i:s'));
        $this->assertTrue($location->note_base_detached, 'note_base_detached is a boolean');
    }

    // --- DescribeLane: the attempt's kind goes with the attempt ---

    #[Test]
    public function clearing_the_lanes_attempt_also_clears_its_kind(): void
    {
        $lane = new DescribeLane([
            'node_id'            => self::NODE_A,
            'attempt_id'         => (string) Str::uuid(),
            'attempt_project_id' => (string) Str::uuid(),
            'attempt_started_at' => Carbon::now(),
            'attempt_until'      => Carbon::now()->addMinutes(5),
            'attempt_work'       => 'note',
        ]);

        $lane->clearAttempt();

        $this->assertNull($lane->attempt_id, 'premise: the attempt is cleared');
        $this->assertNull($lane->attempt_work, 'attempt_work is cleared with the attempt');
    }

    private function newNote(array $attributes = []): ChangeNote
    {
        return new ChangeNote($attributes + [
            'user_id'      => (string) Str::uuid(),
            'project_id'   => (string) Str::uuid(),
            'text'         => 'Added change notes.',
            'written_at'   => Carbon::parse('2026-12-10 12:00:00'),
            'period_start' => Carbon::parse('2026-12-10 10:00:00'),
            'period_end'   => Carbon::parse('2026-12-10 11:58:00'),
            'model'        => 'qwen2.5-coder',
            'change_kind'  => 'commits',
        ]);
    }

    private function newLocation(array $attributes): ProjectLocation
    {
        return new ProjectLocation($attributes + [
            'node_id'       => self::NODE_A,
            'project_id'    => (string) Str::uuid(),
            'holder_epoch'  => 1,
            'path'          => '/a',
            'path_hash'     => str_repeat('a', 64),
            'next_check_at' => Carbon::now(),
        ]);
    }
}
