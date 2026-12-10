<?php

namespace Tests\Unit\Models;

use Carbon\CarbonInterface;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The pull columns on the per-node location model: datetimes, the switch
 * as a boolean, the counts as integers, and the stored message cut to one
 * line of 255 characters before it reaches the database. The model stays
 * unbridged: no pull state is ever published.
 */
class PullLocationColumnsTest extends TestCase
{
    private const DATETIMES = [
        'pull_next_at',
        'pull_requested_at',
        'pull_queued_at',
        'pull_started_at',
        'pull_until',
        'pull_result_at',
        'pull_fetched_at',
        'pull_interrupted_at',
    ];

    private const COUNTS = ['pull_commits', 'pull_ahead', 'pull_behind', 'pull_failures'];

    #[Test]
    public function the_pull_datetimes_are_cast_to_dates(): void
    {
        foreach (self::DATETIMES as $column) {
            $location = new ProjectLocation();
            $location->setAttribute($column, '2026-12-09 10:15:00');

            $value = $location->getAttribute($column);
            $this->assertInstanceOf(CarbonInterface::class, $value, "{$column} is a date");
            $this->assertSame('2026-12-09 10:15:00', $value->format('Y-m-d H:i:s'), "{$column} keeps its time");
        }
    }

    #[Test]
    public function the_pull_switch_is_a_boolean(): void
    {
        $location = new ProjectLocation();

        $location->setAttribute('pull_enabled', 1);
        $this->assertTrue($location->getAttribute('pull_enabled'));

        $location->setAttribute('pull_enabled', '0');
        $this->assertFalse($location->getAttribute('pull_enabled'));
    }

    #[Test]
    public function the_pull_counts_are_integers(): void
    {
        foreach (self::COUNTS as $column) {
            $location = new ProjectLocation();
            $location->setAttribute($column, '7');

            $this->assertSame(7, $location->getAttribute($column), "{$column} is an integer");
        }
    }

    #[Test]
    public function the_pull_message_is_cut_to_one_line_of_255_characters(): void
    {
        $message = "Not pulled: the fetch failed: \n".str_repeat("\u{1F600}", 300);
        $location = new ProjectLocation();

        $location->setAttribute('pull_message', $message);

        $stored = $location->getAttributes()['pull_message'];
        $this->assertSame(TextCut::line($message, 255), $stored);
        $this->assertSame(255, mb_strlen($stored, 'UTF-8'));
        $this->assertStringNotContainsString("\n", $stored);
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'), 'no four-byte character is split');
    }

    #[Test]
    public function a_null_pull_message_stays_null(): void
    {
        $location = new ProjectLocation();
        $location->setAttribute('pull_message', null);

        $this->assertNull($location->getAttributes()['pull_message']);
    }

    #[Test]
    public function the_location_model_stays_unbridged(): void
    {
        $this->assertNotContains(
            EloquentMultiChainBridge::class,
            class_uses_recursive(ProjectLocation::class),
            'the pull state is per-node working data and is never published'
        );
    }
}
