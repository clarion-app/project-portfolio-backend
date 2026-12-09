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
 * A repeated delivery of change-note work never makes a second request or
 * a second note, and change notes share the description run's one chain of
 * jobs: a copied queue row, a second delivery, an old job arriving after a
 * new run started each do nothing; a note attempt whose lease lapsed is
 * ended by the next sweep, stays counted, and its late answer is thrown
 * away; a sweep between any two links of a run mixing descriptions and
 * notes says `busy`, and the run makes exactly its 20 requests.
 *
 * Sequential, on the database queue of the fast suite: every job runs
 * through `queue:work --once`, every sweep through Artisan, every request
 * through llm-client's real one-shot path against a stand-in server.
 */
class RedeliveryTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const MODEL = 'model-one';

    private GitRepoBuilder $builder;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->start = Carbon::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($this->start);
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
    public function a_copied_queue_row_of_a_note_job_does_nothing(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        [$first, $second] = $this->owed(2);

        $this->at(30);
        $this->assertSame('queued', $this->describe());
        $copy = $this->copyQueuedJob();

        $this->workQueueOnce();
        $noted = $this->notedProjects($s);
        $this->assertCount(1, $noted, 'the original made its request');
        $this->assertNextJob($copy, 'premise: the copy is next');

        $this->assertWorkingNextChangesNothing($s, 'the copy');
        $this->assertSame(1, DB::table('jobs')->count(), 'only the run\'s next link is left');

        $this->workUntilEmpty();
        $this->assertSame([$noted[0], $this->other($noted[0], $first, $second)], $this->notedProjects($s), 'one request per project');
        $this->assertCount(1, $this->notesOf($first), 'one note');
        $this->assertCount(1, $this->notesOf($second), 'one note');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_second_delivery_of_a_note_job_does_nothing(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        [$id] = $this->owed(1);

        $this->at(30);
        $this->assertSame('queued', $this->describe());
        // Reserved once before by a worker that never finished it.
        DB::table('jobs')->update(['attempts' => 1]);

        $this->assertWorkingNextChangesNothing($s, 'the second delivery');
        $this->assertSame(0, DB::table('jobs')->count(), 'the second delivery is done with');
        $this->assertNoFailedJobs();
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note');

        // Its run waits out the lost job, then a new run notes the project.
        $this->assertSame('busy', $this->describe());
        Carbon::setTestNow($this->minute(30)->addSeconds(30 + (int) config('project-portfolio.queued_pending_seconds') + 1));
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame([$id], $this->notedProjects($s), 'one request');
        $this->assertCount(1, $this->notesOf($id), 'one note');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function an_old_note_job_from_an_earlier_run_does_nothing_in_a_new_run(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        [$first, $second] = $this->owed(2);
        config(['project-portfolio.describe_per_run_limit' => 1]);

        $this->at(30);
        $this->assertSame('queued', $this->describe());
        $old = (array) DB::table('jobs')->first();
        $this->workUntilEmpty();
        $noted = $this->notedProjects($s);
        $this->assertCount(1, $noted, 'premise: the first run made its one request');
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason']);

        // The first run's job arrives again, after the next run started.
        $copy = $this->insertJob($old);
        $this->at(31);
        $this->assertSame('queued', $this->describe());
        $this->assertNextJob($copy, 'premise: the old job is next');

        $this->assertWorkingNextChangesNothing($s, 'the old job');

        $this->workUntilEmpty();
        $this->assertSame([$noted[0], $this->other($noted[0], $first, $second)], $this->notedProjects($s), 'the new run\'s own job notes the next project');
        $this->assertCount(1, $this->notesOf($first), 'one note');
        $this->assertCount(1, $this->notesOf($second), 'one note');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_lapsed_note_attempt_is_ended_by_the_next_sweep_stays_counted_and_its_late_answer_is_discarded(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        [$id] = $this->owed(1);
        $s->script(ModelStandIn::ok('The late answer.'), ModelStandIn::ok('The answer of the new run.'));

        $this->at(30);
        $this->assertSame('queued', $this->describe());
        $lapsed = null;
        $sweep = null;
        $after = null;
        $state = $this->duringTheRequest(function () use (&$lapsed, &$sweep, &$after): void {
            // The request outlives the attempt's lease; the next sweep runs.
            $lapsed = $this->lane();
            Carbon::setTestNow(Carbon::parse($lapsed['attempt_until'], 'UTC')->addSecond());
            $sweep = $this->describe();
            $after = $this->lane();
        });
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($state);

        $this->assertSame('note', $lapsed['attempt_work'], 'premise: a note attempt was in flight');
        $this->assertSame('queued', $sweep, 'the sweep after the lease ends the run and starts another');
        $this->assertNotSame($lapsed['run_id'], $after['run_id'], 'a new run');
        $this->assertNull($after['attempt_id'], 'the lapsed attempt is no longer the lane\'s');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'the late answer is discarded');
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->where('attempt_id', $lapsed['attempt_id'])->count(), 'the lapsed request is still counted');
        $this->assertNotSame($lapsed['attempt_id'], $this->noteColumns($id)['note_attempt_id'], 'the late record leaves no attempt of its own behind');

        $this->workUntilEmpty();
        $this->assertSame([$id, $id], $this->notedProjects($s), 'the new run asks again');
        $notes = $this->notesOf($id);
        $this->assertCount(1, $notes, 'one note');
        $this->assertSame('The answer of the new run.', $notes[0]['text'], 'the new run\'s answer, never the late one');
        $this->assertSame(2, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'both note requests are counted');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_sweep_between_every_link_of_a_mixed_run_is_busy_and_the_run_makes_its_twenty(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $noted = $this->owed(15);
        $described = $this->pending(15, 'fresh', 40);
        $before = count($s->requests());

        $minute = 41;
        $this->at($minute);
        $this->assertSame('queued', $this->describe());
        $runId = $this->lane()['run_id'];

        $sweeps = 0;
        $jobs = 0;
        while (DB::table('jobs')->count() > 0) {
            $this->assertLessThan(25, ++$jobs, 'the run ends');
            $this->workQueueOnce();
            if (DB::table('jobs')->count() === 0) {
                break;
            }
            $this->at(++$minute);
            $this->assertSame('busy', $this->describe(), "between link {$jobs} and the next");
            $this->assertSame($runId, $this->lane()['run_id'], 'one run throughout');
            $sweeps++;
        }

        $this->assertSame(19, $sweeps, 'a sweep ran between every two links');
        $requests = array_slice($s->requests(), $before);
        $this->assertCount(20, $requests, 'exactly 20 in that run');
        $notes = array_values(array_filter($requests, static fn (array $r): bool => ($r['messages'][0]['content'] ?? null) === self::NOTE_INSTRUCTIONS));
        $this->assertCount(5, $notes, 'the never-described projects first, then 5 of the notes');
        $this->assertSame(20, (int) $this->lane()['run_sent']);
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason']);
        foreach ($described as $id) {
            $this->assertNotNull($this->projectRow($id)['description'], 'every never-described project was described');
        }
        $this->assertCount(5, DB::table('project_portfolio_change_notes')->whereIn('project_id', $noted)->get(), 'five notes');
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /**
     * $count plain directories added and checked one second apart, all
     * described by one run at minute 1, then each changed (a file in a
     * folder they already had) and checked again at minute 20: each owes a
     * change note. Returns their ids in the order added.
     *
     * @return list<string>
     */
    private function owed(int $count): array
    {
        $ids = $this->pending($count, 'owed', 0);
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: one run describes them');
        foreach ($ids as $id) {
            $this->assertNotNull($this->projectRow($id)['description'], 'premise: described');
        }

        foreach ($ids as $i => $id) {
            file_put_contents($this->builder->root().'/owed-'.$i.'/docs/change.txt', "Changed.\n");
        }
        $this->scanAt($this->minute(20), ...$ids);
        foreach ($ids as $id) {
            $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed');
        }

        return $ids;
    }

    /**
     * $count checked plain directories named {$prefix}-{n}, each with a
     * README carrying a unique marker and a docs/ folder, added one second
     * apart from minute $minute. Returns their ids in the order added.
     *
     * @return list<string>
     */
    private function pending(int $count, string $prefix, int $minute): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            Carbon::setTestNow($this->minute($minute)->addSeconds($i));
            $dir = $this->builder->plainDir($prefix.'-'.$i);
            file_put_contents($dir.'/README.md', 'Marker '.$prefix.' '.$i.".\n");
            mkdir($dir.'/docs');
            file_put_contents($dir.'/docs/index.txt', "Index.\n");
            $id = $this->addAndCheck($dir);
            $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: the check found material');
            $ids[] = $id;
        }

        return $ids;
    }

    private function minute(int $minutes): Carbon
    {
        return $this->start->copy()->addMinutes($minutes);
    }

    /** Half a minute into minute $minutes, as a sweep would run. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->minute($minutes)->addSeconds(30));
    }

    /** @return list<string> the project each change-note request the stand-in received was for, in order */
    private function notedProjects(ModelStandIn $standIn): array
    {
        return array_map(function (array $request): string {
            $project = (string) self::noteSection(self::requestText($request), 'PROJECT');
            $this->assertSame(1, preg_match('/^Name: (owed-\d+)$/m', $project, $m), 'each note request names one project');
            $id = DB::table('project_portfolio_projects')->where('name', $m[1])->value('id');
            $this->assertNotNull($id, "the project {$m[1]} exists");

            return (string) $id;
        }, self::noteRequests($standIn));
    }

    /** Of the two projects $a and $b, the one that is not $one. */
    private function other(string $one, string $a, string $b): string
    {
        $this->assertContains($one, [$a, $b], 'premise: one of the two projects');

        return $one === $a ? $b : $a;
    }

    /** Copy the one queued job into a second queue row. Returns the copy's id. */
    private function copyQueuedJob(): int
    {
        $jobs = DB::table('jobs')->get();
        $this->assertCount(1, $jobs, 'premise: one job queued');

        return $this->insertJob((array) $jobs[0]);
    }

    /** Insert $job (a queue row) again, as a fresh, unreserved row. Returns its id. */
    private function insertJob(array $job): int
    {
        unset($job['id']);
        $job['attempts'] = 0;
        $job['reserved_at'] = null;

        return (int) DB::table('jobs')->insertGetId($job);
    }

    private function assertNextJob(int $id, string $message): void
    {
        $this->assertSame($id, (int) DB::table('jobs')->whereNull('reserved_at')->min('id'), $message);
    }

    /**
     * Work the next queued job and assert it changed nothing: no request,
     * the lane, the ledger, the locations, the projects and the notes as
     * before, and no job queued.
     */
    private function assertWorkingNextChangesNothing(ModelStandIn $standIn, string $what): void
    {
        $before = $this->state();
        $requests = count($standIn->requests());
        $jobs = DB::table('jobs')->count();

        $this->workQueueOnce();

        $this->assertCount($requests, $standIn->requests(), "{$what} makes no request");
        $this->assertSame($before, $this->state(), "{$what} changes nothing");
        $this->assertSame($jobs - 1, DB::table('jobs')->count(), "{$what} queues nothing");
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function state(): array
    {
        $rows = static fn (string $table, string $key): array => DB::table($table)->orderBy($key)->get()
            ->map(fn ($row) => (array) $row)->all();

        return [
            'lane'      => $rows('project_portfolio_describe_lanes', 'node_id'),
            'ledger'    => $rows('project_portfolio_description_requests', 'attempt_id'),
            'locations' => $rows('project_portfolio_locations', 'project_id'),
            'projects'  => $rows('project_portfolio_projects', 'id'),
            'notes'     => $rows('project_portfolio_change_notes', 'id'),
        ];
    }
}
