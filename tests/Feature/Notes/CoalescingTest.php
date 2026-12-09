<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * At most one change note per project an hour, and nothing lost, driven
 * minute by minute the way production runs it (`project-portfolio:scan`,
 * then `project-portfolio:describe` and the queue, every minute), on a
 * real repository and llm-client's real request to a stand-in:
 *
 * - a note at 10:00, then commits at 10:10, 10:25 and 10:40, each seen by
 *   a check: no request before 11:00, the project is not shown as
 *   "summary pending" while only the hourly rule holds it, and the first
 *   request after 11:00 carries all three subjects, newest first, for one
 *   note;
 * - a commit made while a request is in flight (after the material was
 *   read, before the answer is recorded), and seen by a check in that
 *   time, is not in that note, stays owed, and is the next note's, no
 *   sooner than an hour after the first;
 * - the clock moving backwards after a note never shortens the hour: no
 *   request until an hour after the note by the clock, and every later
 *   note is dated after it.
 */
class CoalescingTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private GitRepoBuilder $builder;

    private ModelStandIn $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        [$this->s] = $this->chosenStandIn();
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
    public function changes_within_the_hour_wait_for_one_note_that_covers_them_all(): void
    {
        $dir = $this->builder->repo('coalesced');
        $id = $this->added($dir);

        $this->builder->commit($dir, 'Before ten', ['a.txt' => "a\n"]);
        $firstNoteAt = $this->noteAt($id, '2026-12-10 10:00:00');
        $base = $this->noteColumns($id)['note_base_fingerprint'];

        $commits = [
            '10:10' => 'First change within the hour',
            '10:25' => 'Second change within the hour',
            '10:40' => 'Third change within the hour',
        ];
        $seen = [];
        $heldMinutes = 0;
        for ($at = $firstNoteAt->copy()->addMinute(); $at->lessThan(Carbon::parse('2026-12-10 11:00:00', 'UTC')); $at->addMinute()) {
            Carbon::setTestNow($at->copy());
            $minute = $at->format('H:i');
            if (isset($commits[$minute])) {
                $this->assertSame(count($seen), array_search($minute, array_keys($commits), true), "premise: the change before {$minute} was seen by a check");
                $this->builder->commit($dir, $commits[$minute], ['change-'.str_replace(':', '', $minute).'.txt' => $minute."\n"]);
            }
            $this->runScan();
            $this->describeAndWork();
            $this->assertNoFailedJobs();

            $this->assertCount(1, self::noteRequests($this->s), "no request before 11:00 (at {$minute})");

            $columns = $this->noteColumns($id);
            if ($columns['note_seen_fingerprint'] !== $base && ! in_array($columns['note_seen_fingerprint'], $seen, true)) {
                $seen[] = $columns['note_seen_fingerprint'];
            }
            if ($columns['note_owed_since'] !== null) {
                $heldMinutes++;
                $shown = $this->shownProject($id);
                $this->assertFalse($shown['summary_pending'], "not summary pending while only the hourly rule waits (at {$minute})");
                $this->assertNull($shown['summary_pending_reason'], "no pending reason while only the hourly rule waits (at {$minute})");
            }
        }
        $this->assertCount(3, $seen, 'premise: a check saw each of the three changes');
        $this->assertGreaterThanOrEqual(40, $heldMinutes, 'premise: a note was owed from the first check after 10:10');

        Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00', 'UTC'));
        $this->runScan();
        $this->assertSame('queued', $this->describeAndWork(), 'the hour is over at 11:00');
        $this->assertNoFailedJobs();
        $text = $this->oneNoteRequest($this->s, 1, 'the first request after 11:00: ');
        $this->assertSame(array_reverse(array_values($commits)), $this->sectionLines($text, 'COMMIT SUBJECTS'), 'all three subjects, newest first');

        $this->everyMinuteFor(10);
        $this->assertCount(2, self::noteRequests($this->s), 'one request for the three changes');
        $notes = $this->notesOf($id);
        $this->assertCount(2, $notes, 'the 10:00 note and one note for the three changes');
        $this->assertSame('2026-12-10 11:00:00', Carbon::parse($notes[1]['written_at'])->toDateTimeString());
        $this->assertSame('2026-12-10 10:00:00', Carbon::parse($notes[1]['period_start'])->toDateTimeString(), 'the period starts where the last note ended');
    }

    #[Test]
    public function a_change_made_during_the_request_is_left_for_the_next_note_an_hour_later(): void
    {
        $dir = $this->builder->repo('in-flight');
        $id = $this->added($dir);

        $gathered = $this->builder->commit($dir, 'Before the request', ['a.txt' => "a\n"]);
        $this->scanAt(Carbon::parse('2026-12-10 09:20:00', 'UTC'), $id);
        $gatherAt = Carbon::parse('2026-12-10 09:21:00', 'UTC');
        Carbon::setTestNow($gatherAt);

        $during = '';
        $seenDuring = null;
        $state = $this->duringTheRequest(function () use ($dir, $id, &$during, &$seenDuring): void {
            $during = $this->builder->commit($dir, 'Made during the request', ['b.txt' => "b\n"]);
            // A check that sees it before the answer is recorded.
            Carbon::setTestNow(Carbon::parse('2026-12-10 09:36:00', 'UTC'));
            $this->runScan();
            $seenDuring = $this->locationRow($id)['note_seen_fingerprint'];
        });
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertRanDuringTheRequest($state);
        $this->assertNoFailedJobs();
        $this->assertSame('2026-12-10 09:36:00', Carbon::parse($this->locationRow($id)['last_checked_at'])->toDateTimeString(), 'premise: a check ran during the request');

        $text = $this->oneNoteRequest($this->s, 0, 'the in-flight request: ');
        $this->assertSame(['Before the request'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the subjects up to the head the material was read from');
        $this->assertStringNotContainsString('Made during the request', $text, 'the commit made during the request is not in this note');
        $notes = $this->notesOf($id);
        $this->assertCount(1, $notes, 'one note');
        $this->assertSame($gatherAt->toDateTimeString(), Carbon::parse($notes[0]['period_end'])->toDateTimeString(), 'the note ends when the material was read');
        $firstWritten = Carbon::parse($notes[0]['written_at'], 'UTC');

        $columns = $this->noteColumns($id);
        $this->assertSame($gathered, $columns['note_base_head_oid'], 'the starting point is the head the material was read from');
        $this->assertNotNull($seenDuring, 'premise: the check during the request recorded what it saw');
        $this->assertNotSame($seenDuring, $columns['note_base_fingerprint'], 'the starting point is what was read, not what the check saw meanwhile');

        // The note's starting point is what was read; the next check sees
        // the commit made since as a change again.
        $this->scanAt(null, $id);
        $columns = $this->noteColumns($id);
        $this->assertSame($gathered, $columns['note_base_head_oid'], 'the check leaves the starting point');
        $this->assertSame($seenDuring, $columns['note_seen_fingerprint'], 'the next check sees the commit made during the request');
        $this->assertNotNull($columns['note_owed_since'], 'the commit made during the request is owed');

        $nextAt = null;
        for ($i = 0; $i < 90 && $nextAt === null; $i++) {
            $this->everyMinuteFor(1);
            if (count(self::noteRequests($this->s)) > 1) {
                $nextAt = Carbon::now('UTC');
            }
        }
        $this->assertNotNull($nextAt, 'the change made during the request gets the next note');
        $this->assertGreaterThanOrEqual(3600, $nextAt->getTimestamp() - $firstWritten->getTimestamp(), 'no sooner than an hour after the first note');
        $next = $this->oneNoteRequest($this->s, 1, 'the next note: ');
        $this->assertSame(['Made during the request'], $this->sectionLines($next, 'COMMIT SUBJECTS'), 'the next note covers the commit made during the request, and only it');
        $this->assertCount(2, $this->notesOf($id), 'two notes');
        $this->assertSame($during, $this->noteColumns($id)['note_base_head_oid'], 'the starting point moves to it');
    }

    #[Test]
    public function a_clock_moved_backwards_never_shortens_the_hour(): void
    {
        $dir = $this->builder->repo('clock-back');
        $id = $this->added($dir);

        $this->builder->commit($dir, 'Before the note', ['a.txt' => "a\n"]);
        $noted = $this->noteAt($id, '2026-12-10 11:02:00');

        $this->builder->commit($dir, 'After the clock moved back', ['b.txt' => "b\n"]);
        $this->scanAt(Carbon::parse('2026-12-10 11:17:00', 'UTC'), $id);
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: the change is owed');

        // The clock moves back by 47 minutes, to 10:30.
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:30:00', 'UTC'));
        $this->runScan();
        $this->assertNotSame('queued', $this->describeAndWork(), 'no run at 10:30');
        $this->assertCount(1, self::noteRequests($this->s), 'no request at 10:30');
        $this->assertFalse($this->shownProject($id)['summary_pending'], 'not pending while the hour since the note runs');

        $written = $this->untilTheNextNote(2, 120);
        $this->assertTrue($written->greaterThanOrEqualTo($noted->copy()->addHour()), 'no request until an hour after the note by the clock (got one at '.$written->toDateTimeString().')');
        $notes = $this->notesOf($id);
        $this->assertCount(2, $notes, 'one note for the change');
        $secondAt = Carbon::parse($notes[1]['written_at'], 'UTC');
        $this->assertTrue($secondAt->greaterThanOrEqualTo($noted), 'a later note is never dated before the earlier one');
        $this->assertFalse(Carbon::parse($notes[1]['period_start'])->greaterThan(Carbon::parse($notes[1]['period_end'])), 'its period does not end before it starts');
        $this->assertSame(['After the clock moved back'], $this->sectionLines($this->oneNoteRequest($this->s, 1), 'COMMIT SUBJECTS'));

        // The note after it waits a full hour from it.
        $this->builder->commit($dir, 'After the second note', ['c.txt' => "c\n"]);
        $third = $this->untilTheNextNote(3, 120);
        $this->assertGreaterThanOrEqual(3600, $third->getTimestamp() - $secondAt->getTimestamp(), 'the following note waits a full hour from it');
    }

    // ------------------------------------------------------------------

    /** Add $dir (its first check sets the starting point) and describe it first. Returns the project id. */
    private function added(string $dir): string
    {
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $this->s);

        return $id;
    }

    /**
     * A check a minute before $at sees the change made since the starting
     * point; at $at the describe sweep and the queue write its note.
     * Returns $at.
     */
    private function noteAt(string $id, string $at): Carbon
    {
        $when = Carbon::parse($at, 'UTC');
        $this->scanAt($when->copy()->subMinute(), $id);
        Carbon::setTestNow($when->copy());
        $before = count(self::noteRequests($this->s));
        $this->assertSame('queued', $this->describeAndWork(), "premise: the note at {$at} is asked for");
        $this->assertNoFailedJobs();
        $this->assertCount($before + 1, self::noteRequests($this->s), "premise: one request at {$at}");
        $notes = $this->notesOf($id);
        $this->assertSame($when->toDateTimeString(), Carbon::parse(end($notes)['written_at'])->toDateTimeString(), "premise: the note is written at {$at}");

        return $when;
    }

    /**
     * Every minute (scan, describe sweep, queue) until the stand-in has
     * received $requests note requests; fails after $minutes. Returns the
     * minute the last one was made.
     */
    private function untilTheNextNote(int $requests, int $minutes): Carbon
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->everyMinuteFor(1);
            $this->assertNoFailedJobs();
            $made = count(self::noteRequests($this->s));
            $this->assertLessThanOrEqual($requests, $made, 'one request at a time');
            if ($made === $requests) {
                return Carbon::now('UTC');
            }
        }
        $this->fail("no note request within {$minutes} minutes");
    }
}
