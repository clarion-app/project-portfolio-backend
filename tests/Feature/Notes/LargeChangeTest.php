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
 * A change set of any size still gives one change note within the request
 * budget, through the real run (scan, describe sweep, queue, stand-in) on
 * real repositories and directories:
 *
 * - 600 commits and 3,000 changed files since the starting point: one
 *   request of at most 16,000 estimated tokens keeping the newest subjects
 *   and the largest changes, with every omission counted;
 * - line counts of more than 50,000 files: the first 50,000 are counted and
 *   the request says the counts were cut short;
 * - the commit count or the line counts timing out: the note is still
 *   made and says what was not available;
 * - the check's shared deadline passing during the line counts, with no
 *   git command reaching its own timeout: the same, never a refusal;
 * - a plain directory beyond the 5,000-file cap: the comparison says it
 *   was limited.
 */
class LargeChangeTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    /** The estimated-token budget of one request (one token per two bytes, rounded up). */
    private const TOKEN_BUDGET = 16000;

    private const NO_COUNT = 'The commit count was not available.';

    private const NO_LINE_COUNTS = 'Line counts were not available.';

    private const CUT_SHORT = 'Line counts cover only the first 50,000 files.';

    private const CAPPED = 'The comparison was limited to the first 5,000 files.';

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
    public function six_hundred_commits_and_three_thousand_files_give_one_request_within_the_budget(): void
    {
        $dir = $this->builder->repo('large');
        $id = $this->added($dir);

        $subjects = [];
        $lines = [];
        $commits = [];
        for ($i = 0; $i < 600; $i++) {
            $subject = sprintf('Change %03d: ', $i).str_repeat('a detailed account of the work ', 5);
            $files = [];
            for ($j = 0; $j < 5; $j++) {
                $n = $i * 5 + $j;
                $path = sprintf('src/area-%02d/%sfile-%04d.txt', $n % 40, str_repeat('long-segment-', 7), $n);
                $count = ($n * 7) % 97 + 1;
                $files[$path] = str_repeat("x\n", $count);
                $lines[$path] = $count;
            }
            $subjects[] = $subject;
            $commits[] = [$subject, $files];
        }
        $this->builder->importCommits($dir, $commits);

        $this->assertSame('queued', $this->scanAndNote($id), 'the change starts a run');
        $request = self::noteRequests($this->s);
        $this->assertCount(1, $request, 'one request');
        $text = self::requestText($request[0]);
        $this->assertLessThanOrEqual(self::TOKEN_BUDGET, intdiv(strlen($text) + 1, 2), 'the request is within 16,000 estimated tokens');

        // The newest subjects, newest first; the rest counted.
        $subjectLines = $this->sectionLines($text, 'COMMIT SUBJECTS');
        $kept = array_values(array_filter($subjectLines, static fn (string $line): bool => str_starts_with($line, 'Change ')));
        $this->assertNotSame([], $kept, 'some subjects are kept');
        $this->assertSame(array_slice(array_reverse(array_map('rtrim', $subjects)), 0, count($kept)), $kept, 'the newest subjects are kept, newest first');
        $this->assertSame(
            [...$kept, sprintf('%d older commit subjects were left out.', 600 - count($kept))],
            $subjectLines,
            'the older subjects are counted',
        );

        // The largest changes, largest first (ties by path); the rest counted.
        $expected = array_keys($lines);
        usort($expected, static fn (string $a, string $b): int => $lines[$b] <=> $lines[$a] ?: strcmp($a, $b));
        $expected = array_map(static fn (string $path): string => '+'.$lines[$path].' -0 '.$path, $expected);
        $diffLines = $this->sectionLines($text, 'DIFF STATISTICS');
        $entries = array_values(array_filter($diffLines, static fn (string $line): bool => str_starts_with($line, '+')));
        $this->assertNotSame([], $entries, 'some file changes are kept');
        $this->assertSame(array_slice($expected, 0, count($entries)), $entries, 'the largest changes are kept, largest first');
        $this->assertSame([
            ...$entries,
            sprintf('Totals: 3000 files, %d lines added, 0 lines removed.', array_sum($lines)),
            sprintf('%d smaller file changes were left out.', 3000 - count($entries)),
        ], $diffLines, 'totals over every file, and the smaller changes counted');

        $this->assertCount(1, $this->notesOf($id), 'one note');
        $this->assertSame('commits', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function line_counts_beyond_fifty_thousand_files_are_cut_short_and_said_so(): void
    {
        $dir = $this->builder->repo('bulk');
        $id = $this->added($dir);

        $files = [];
        for ($n = 0; $n < 50001; $n++) {
            $files[sprintf('bulk/f-%05d.txt', $n)] = '';
        }
        $this->builder->importCommits($dir, [['Add fifty thousand and one files', $files]]);

        $this->assertSame('queued', $this->scanAndNote($id), 'the change starts a run');
        $text = $this->oneNoteRequest($this->s);
        $diff = $this->sectionLines($text, 'DIFF STATISTICS');
        $this->assertContains('Totals: 50000 files, 0 lines added, 0 lines removed.', $diff, 'the line counts stop after 50,000 files');
        $this->assertContains(self::CUT_SHORT, $diff, 'the request says the counts were cut short');
        $this->assertSame(['Add fifty thousand and one files'], $this->sectionLines($text, 'COMMIT SUBJECTS'));
        $this->assertCount(1, $this->notesOf($id), 'one note');
    }

    #[Test]
    public function line_counts_timing_out_still_give_a_note_that_says_so(): void
    {
        $dir = $this->builder->repo('slow-diff');
        $id = $this->added($dir);
        $this->builder->commit($dir, 'A change', ['a.txt' => "a\n"]);
        $this->scanAt(null, $id);

        config(['project-portfolio.git_timeout_seconds' => 1]);
        $this->builder->sleepFor($dir, 3, ['diff']);
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();

        $text = $this->oneNoteRequest($this->s);
        $this->assertSame(['A change'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the commit count was read');
        $this->assertSame([self::NO_LINE_COUNTS], $this->sectionLines($text, 'DIFF STATISTICS'), 'no line counts, and the request says so');
        $this->assertNoted($id);
    }

    #[Test]
    public function the_commit_count_timing_out_still_gives_a_note_without_count_or_line_counts(): void
    {
        $dir = $this->builder->repo('slow-count');
        $id = $this->added($dir);
        $this->builder->commit($dir, 'A change', ['a.txt' => "a\n"]);
        $this->scanAt(null, $id);

        config(['project-portfolio.git_timeout_seconds' => 1]);
        $this->builder->sleepFor($dir, 3, ['rev-list']);
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();

        $text = $this->oneNoteRequest($this->s);
        $this->assertSame(['A change', self::NO_COUNT], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the request says the count was not available');
        $this->assertSame([self::NO_LINE_COUNTS], $this->sectionLines($text, 'DIFF STATISTICS'), 'the later step is dropped too');
        $this->assertNoted($id);
    }

    #[Test]
    public function the_shared_deadline_passing_during_the_line_counts_still_gives_a_note(): void
    {
        $dir = $this->builder->repo('deadline');
        $id = $this->added($dir);
        $this->builder->commit($dir, 'A change', ['a.txt' => "a\n"]);
        $this->scanAt(null, $id);

        // Each slow command stays well within its own 4 s limit; the two
        // together pass the check's 6 s deadline while the line counts run.
        config(['project-portfolio.check_seconds' => 6, 'project-portfolio.git_timeout_seconds' => 4]);
        $this->builder->sleepFor($dir, 3, ['rev-list', 'diff']);
        $started = microtime(true);
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $elapsed = microtime(true) - $started;
        $this->assertNoFailedJobs();

        $this->assertLessThan(6 + 3, $elapsed, 'premise: the line counts were stopped at the deadline, not left to their own limit');
        $text = $this->oneNoteRequest($this->s);
        $this->assertSame(['A change'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'premise: the commit count finished within its limit');
        $this->assertSame([self::NO_LINE_COUNTS], $this->sectionLines($text, 'DIFF STATISTICS'), 'no line counts, and the request says so');
        $this->assertNoted($id);
    }

    #[Test]
    public function a_plain_directory_beyond_the_file_cap_says_the_comparison_was_limited(): void
    {
        $dir = $this->builder->plainDir('many-files');
        file_put_contents($dir.'/README.md', "Many files.\n");
        file_put_contents($dir.'/a-first.txt', "first\n");
        for ($n = 0; $n < 5010; $n++) {
            file_put_contents(sprintf('%s/bulk-%04d.txt', $dir, $n), '');
        }
        $id = $this->added($dir);

        file_put_contents($dir.'/a-first.txt', "first, and longer now\n");
        $this->assertSame('queued', $this->scanAndNote($id), 'the change starts a run');

        $text = $this->oneNoteRequest($this->s);
        $this->assertSame(['modified a-first.txt', self::CAPPED], $this->sectionLines($text, 'CHANGED FILES'), 'the change, and the cap stated');
        $this->assertCount(1, $this->notesOf($id), 'one note');
    }

    // ------------------------------------------------------------------

    /** Add $dir (its first check sets the starting point) and describe it first. Returns the project id. */
    private function added(string $dir): string
    {
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $this->s);

        return $id;
    }

    /** One note was written and the attempt was not refused or failed. */
    private function assertNoted(string $id): void
    {
        $this->assertCount(1, $this->notesOf($id), 'one note');
        $columns = $this->noteColumns($id);
        $this->assertNull($columns['note_failed_at'], 'not refused');
        $this->assertNull($columns['note_reason'], 'no failure sentence');
        $this->assertNull($columns['note_owed_since'], 'nothing more is owed');
    }
}
