<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * Ambient Context and a change-note job: the job is queued by the describe
 * sweep while the dispatcher's Context holds a run id and a task budget
 * id. The note request carries neither (its usage record has no run id or
 * budget from it), and once the job has run, the worker's Context holds
 * exactly what the job found there, after a success and after a failure.
 */
class ContextTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private GitRepoBuilder $builder;

    private string $runId;

    private string $budgetId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->runId = (string) Str::uuid();
        $this->budgetId = (string) Str::uuid();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Context::flush();
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_note_job_hides_the_dispatching_context_and_puts_it_back_after_a_success(): void
    {
        $id = $this->assertNoteJobKeepsContext(ModelStandIn::ok('A parser was added.'));

        $this->assertCount(1, $this->notesOf($id), 'premise: the job wrote the note');
        $this->assertSame(2, DB::table('usage_records')->count(), "premise: the description's and the note's usage were recorded");
    }

    #[Test]
    public function a_note_job_hides_the_dispatching_context_and_puts_it_back_after_a_failure(): void
    {
        $id = $this->assertNoteJobKeepsContext(ModelStandIn::status(500));

        $this->assertNotNull($this->locationRow($id)['note_reason'], 'premise: the job failed');
    }

    // ------------------------------------------------------------------

    private function assertNoteJobKeepsContext(array $answer): string
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), $answer]);
        $dir = $this->builder->repo('context');
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $s);
        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());

        $this->withDispatchingContext();
        $this->assertSame('queued', $this->describe(), 'the change starts a run');
        // The worker starts with nothing of its own; it takes the job's.
        Context::flush();

        $this->workQueueOnce();

        $this->oneNoteRequest($s);
        $this->assertNoContextInUsage();
        $this->assertWorkerContextIsWhatTheJobFound();
        $this->assertNoFailedJobs();

        return $id;
    }

    private function withDispatchingContext(): void
    {
        Context::add('run_id', $this->runId);
        Context::add('task_budget_id', $this->budgetId);
        Context::add('portfolio_test_marker', 'kept');
    }

    private function assertNoContextInUsage(): void
    {
        foreach (DB::table('usage_records')->get() as $usage) {
            $this->assertNotSame($this->runId, $usage->run_id, 'no run id from the dispatching Context');
            $this->assertNotSame($this->budgetId, $usage->task_budget_id, 'no task budget from the dispatching Context');
        }
    }

    private function assertWorkerContextIsWhatTheJobFound(): void
    {
        $expected = ['run_id' => $this->runId, 'task_budget_id' => $this->budgetId, 'portfolio_test_marker' => 'kept'];
        $held = Context::all();
        ksort($expected);
        ksort($held);
        $this->assertSame($expected, $held, "after the job, the worker's Context holds exactly what the job found");
    }
}
