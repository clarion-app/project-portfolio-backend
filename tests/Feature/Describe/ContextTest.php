<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Ambient Context: a description job queued by the sweep, and a test job
 * queued over HTTP, while the dispatcher's Context holds a run id and a
 * task budget id. The model request carries neither (the usage record has
 * no run id or budget from it), and once the job has run, the worker's
 * Context holds exactly what the job found there, after a success and after
 * a failure alike.
 */
class ContextTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    private string $runId;

    private string $budgetId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->runId = (string) Str::uuid();
        $this->budgetId = (string) Str::uuid();
    }

    protected function tearDown(): void
    {
        Context::flush();
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_description_job_hides_the_dispatching_context_and_puts_it_back_after_a_success(): void
    {
        $this->assertDescribeJobKeepsContext(ModelStandIn::ok('A finch tool.'));
        $this->assertNotNull($this->projectRow($this->lastProjectId)['description'], 'premise: the job succeeded');
        $this->assertSame(1, DB::table('usage_records')->count(), 'premise: its usage was recorded');
    }

    #[Test]
    public function a_description_job_hides_the_dispatching_context_and_puts_it_back_after_a_failure(): void
    {
        $this->assertDescribeJobKeepsContext(ModelStandIn::status(500));
        $this->assertNotNull($this->locationRow($this->lastProjectId)['describe_reason'], 'premise: the job failed');
    }

    #[Test]
    public function a_test_job_hides_the_dispatching_context_and_puts_it_back(): void
    {
        $user = $this->makeUser();
        foreach ([ModelStandIn::ok('OK'), ModelStandIn::status(500)] as $answer) {
            $s = $this->standIn();
            $server = $s->register('S', ['model-one']);
            $s->answer($answer);
            DB::table('usage_records')->delete();

            $this->withDispatchingContext();
            $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
                'server_id' => (string) $server->id,
                'model'     => 'model-one',
            ])->assertStatus(202);
            Context::flush();

            $this->workQueueOnce();

            $this->assertCount(1, $s->requests(), 'premise: the test was sent');
            if ($answer['answer'] === 'text') {
                $this->assertSame(1, DB::table('usage_records')->count(), 'premise: its usage was recorded');
            }
            $this->assertNoContextInUsage();
            $this->assertWorkerContextIsWhatTheJobFound();
            Context::flush();
        }
    }

    // ------------------------------------------------------------------

    private function assertDescribeJobKeepsContext(array $answer): void
    {
        $dir = $this->fixtures->plainDir('finch');
        file_put_contents($dir.'/README.md', "The finch tool.\n");
        $this->addAndCheck($dir);
        [$s] = $this->chosenStandIn([$answer]);

        $this->withDispatchingContext();
        $this->assertSame('queued', $this->describe());
        // The worker starts with nothing of its own; it takes the job's.
        Context::flush();

        $this->workQueueOnce();

        $this->assertCount(1, $s->requests(), 'premise: the description was requested');
        $this->assertNoContextInUsage();
        $this->assertWorkerContextIsWhatTheJobFound();
        $this->assertNoFailedJobs();
    }

    private function withDispatchingContext(): void
    {
        Context::add('run_id', $this->runId);
        Context::add('task_budget_id', $this->budgetId);
        Context::add('portfolio_test_marker', 'kept');
    }

    private function assertNoContextInUsage(): void
    {
        // A failed request may record no usage; whatever is recorded carries neither.
        foreach (DB::table('usage_records')->get() as $usage) {
            $this->assertNotSame($this->runId, $usage->run_id, 'no run id from the dispatching Context');
            $this->assertNotSame($this->budgetId, $usage->task_budget_id, 'no task budget from the dispatching Context');
        }
    }

    private function assertWorkerContextIsWhatTheJobFound(): void
    {
        // The order of the keys is not part of what is held.
        $expected = ['run_id' => $this->runId, 'task_budget_id' => $this->budgetId, 'portfolio_test_marker' => 'kept'];
        $held = Context::all();
        ksort($expected);
        ksort($held);
        $this->assertSame($expected, $held, 'after the job, the worker\'s Context holds exactly what the job found');
    }
}
