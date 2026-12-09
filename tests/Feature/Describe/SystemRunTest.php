<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\SpendingCeiling;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Every description request, answered or failed, is visible in the
 * assistant's run views as system work for the project's owner (and a
 * Test as system work for the user who pressed it), under the source
 * `project-portfolio` and with no conversation. A failed request records
 * no usage and its run is closed as failed with the fixed sentence only.
 * The installation's spending ceiling applies as well as the owner's.
 * Driven through the describe sweep, the database queue and llm-client's
 * real request path against a stand-in.
 */
class SystemRunTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_failed_description_request_is_a_failed_system_run_of_the_owner_with_no_usage(): void
    {
        // Another user exists first, so a run filed under the wrong user shows.
        $this->makeUser();
        $owner = $this->makeUser();
        $dir = $this->fixtures->plainDir('failing');
        file_put_contents($dir.'/README.md', "A project.\n");
        $this->addAndCheck($dir, $owner);
        [$s, $server] = $this->chosenStandIn([ModelStandIn::status(500, 'leaked {authorization} at {host}')]);

        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests(), 'premise: the request reached the stand-in');

        $runs = DB::table('agent_runs')->get();
        $this->assertCount(1, $runs, 'one run for the one request');
        $this->assertSame('system_initiated', $runs[0]->kind);
        $this->assertSame((string) $owner->id, (string) $runs[0]->user_id, 'system work of the project\'s owner');
        $this->assertSame('project-portfolio', $runs[0]->source);
        $this->assertNull($runs[0]->conversation_id, 'no conversation');
        $this->assertSame('failed', $runs[0]->end_state);
        $this->assertSame('The model server refused or failed the request (HTTP 500).', $runs[0]->end_reason, 'closed with the fixed sentence only');
        $this->assertSecretFree((string) $runs[0]->end_reason, $s, $server);
        $this->assertSame(0, DB::table('usage_records')->count(), 'a failed request records no usage');
    }

    #[Test]
    public function an_answered_description_request_is_a_completed_system_run_of_the_owner_with_its_usage(): void
    {
        $this->makeUser();
        $owner = $this->makeUser();
        $dir = $this->fixtures->plainDir('answered');
        file_put_contents($dir.'/README.md', "A project.\n");
        $this->addAndCheck($dir, $owner);
        $this->chosenStandIn([ModelStandIn::ok('A project, described.')]);

        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describeAndWork());

        $runs = DB::table('agent_runs')->get();
        $this->assertCount(1, $runs);
        $this->assertSame((string) $owner->id, (string) $runs[0]->user_id);
        $this->assertSame('project-portfolio', $runs[0]->source);
        $this->assertSame('completed', $runs[0]->end_state);

        $usage = DB::table('usage_records')->get();
        $this->assertCount(1, $usage);
        $this->assertSame((string) $owner->id, (string) $usage[0]->user_id);
        $this->assertSame((string) $runs[0]->id, (string) $usage[0]->run_id, 'the usage belongs to that run');
    }

    #[Test]
    public function the_installations_spending_ceiling_applies_to_description_requests(): void
    {
        $spender = $this->makeUser();
        $owner = $this->makeUser();
        $dir = $this->fixtures->plainDir('ceiling');
        file_put_contents($dir.'/README.md', "A project.\n");
        $projectId = $this->addAndCheck($dir, $owner);
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('Not to be stored.')], 'model-one', ['model-one']);

        // The installation spends past a stop-mode ceiling through one real
        // Test by another user (one input token costs 0.10).
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            'model-one',
            ['reused_input_rate' => '0.00000000', 'fresh_input_rate' => '100000.00000000', 'output_rate' => '0.00000000'],
            Carbon::now()->subHour(),
        );
        $this->actingAs($spender)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => 'model-one',
        ])->assertStatus(202);
        $this->workQueueOnce();
        $this->assertSame(1, DB::table('usage_records')->count(), 'premise: the installation has spent');
        $this->app->make(SpendingCeilingService::class)->upsert(BudgetScope::Installation, SpendingCeiling::INSTALLATION_SCOPE_ID, [
            'amount'           => '5.00',
            'period_type'      => 'day',
            'enforcement_mode' => 'stop',
        ]);
        $sentBefore = count($s->requests());

        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertCount($sentBefore, $s->requests(), 'nothing is sent past the installation\'s ceiling');
        $shown = $this->shownProject($projectId, $owner);
        $this->assertNull($shown['description']);
        $this->assertSame(
            ['code' => 'last_failed', 'message' => 'A spending limit has been reached, so the request was not sent.'],
            $shown['summary_pending_reason'],
        );
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->count(), 'the refused request is not counted');
    }

    #[Test]
    public function a_failed_test_is_a_failed_system_run_of_the_user_who_pressed_test(): void
    {
        $this->makeUser();
        $presser = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('S', ['model-one']);
        $standIn->script(ModelStandIn::status(503, 'down'));

        $this->actingAs($presser)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => 'model-one',
        ])->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertCount(1, $standIn->requests(), 'premise: the test reached the stand-in');

        $runs = DB::table('agent_runs')->get();
        $this->assertCount(1, $runs);
        $this->assertSame((string) $presser->id, (string) $runs[0]->user_id, 'system work of the user who pressed Test');
        $this->assertSame('project-portfolio', $runs[0]->source);
        $this->assertSame('failed', $runs[0]->end_state);
        $this->assertSame(0, DB::table('usage_records')->count());
    }
}
