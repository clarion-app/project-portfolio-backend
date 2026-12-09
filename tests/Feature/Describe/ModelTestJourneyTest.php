<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The Test action, end to end: POST over HTTP, the test job through the
 * database queue, the model through llm-client's real one-shot request
 * against a real stand-in server, and the result read back over HTTP.
 *
 * One small fixed request with no project material and no tools reaches
 * exactly the chosen server and model; every failure is reported in
 * llm-client's (or the package's) fixed sentence, at most 255 characters,
 * free of secrets; one test per user at a time; a re-delivered job does
 * nothing; a test that never finished reads as abandoned. The setting, the
 * description ledger, the run lane and the projects are never touched.
 */
class ModelTestJourneyTest extends TestCase
{
    use ScanChecks;

    private const M1 = 'model-one';

    private const M2 = 'model-two';

    private const INSTRUCTIONS = 'Reply with the single word OK.';

    private const TEXT = 'This is a connection test from Clarion\'s project portfolio. Reply with OK.';

    private const README_MARKER = 'README-MARKER-7d1f0c';

    private const TESTING = 'Testing…';

    private const SUCCEEDED = 'The model answered. This choice works.';

    private const ABANDONED = 'The test did not finish. Try again.';

    private const IN_PROGRESS = ['reason' => 'test_in_progress', 'message' => 'A test you started is still running. Wait for its result.'];

    private const TEST_KEYS = ['id', 'server_id', 'server_name', 'model', 'state', 'message', 'queued_at', 'started_at', 'finished_at'];

    private ProjectFixtures $fixtures;

    /** @var list<ModelStandIn> */
    private array $standIns = [];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->user = $this->makeUser();

        // A checked project on the node, so "no project changes" has
        // something to compare and "no project material" something to leak.
        $dir = $this->fixtures->plainDir('existing-project');
        file_put_contents($dir.'/README.md', '# Existing project '.self::README_MARKER."\n");
        $this->addAndCheck($dir, $this->user);
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the project check has run');
    }

    protected function tearDown(): void
    {
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->standIns = [];
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    // --- success ---

    #[Test]
    public function a_test_sends_one_fixed_request_to_the_chosen_server_and_model_and_reports_success(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $this->user->id);
        $before = $this->untouched();

        $response = $this->requestTest($server, self::M2);

        $response->assertStatus(202);
        $queued = $response->json();
        $this->assertEqualsCanonicalizing(self::TEST_KEYS, array_keys($queued));
        $this->assertSame('queued', $queued['state']);
        $this->assertSame(self::TESTING, $queued['message']);
        $this->assertSame((string) $server->id, $queued['server_id']);
        $this->assertSame('S', $queued['server_name']);
        $this->assertSame(self::M2, $queued['model']);
        $this->assertNotNull($queued['queued_at']);
        $this->assertNull($queued['started_at']);
        $this->assertNull($queued['finished_at']);
        $this->assertSame([], $s->requests(), 'nothing is sent before the job runs');

        $this->workQueueOnce();

        $requests = $s->requests();
        $this->assertCount(1, $requests, 'exactly one request to the chosen server');
        $this->assertSame(self::M2, $requests[0]['model'], 'for the chosen model');
        $this->assertFalse($requests[0]['has_tools'], 'no tools');
        $this->assertSame(
            [
                ['role' => 'system', 'content' => self::INSTRUCTIONS],
                ['role' => 'user', 'content' => self::TEXT],
            ],
            $requests[0]['messages'],
            'the fixed instructions and text, nothing else'
        );
        $this->assertStringNotContainsString(self::README_MARKER, json_encode($requests), 'no project material');
        $this->assertSame([], $decoy->requests(), 'the decoy assigned to every role is never contacted');

        $result = $this->testResult();
        $this->assertSame($queued['id'], $result['id']);
        $this->assertSame('succeeded', $result['state']);
        $this->assertSame(self::SUCCEEDED, $result['message']);
        $this->assertNotNull($result['started_at']);
        $this->assertNotNull($result['finished_at']);

        $records = DB::table('usage_records')->get();
        $this->assertCount(1, $records, 'one usage record');
        $this->assertSame((string) $this->user->id, (string) $records[0]->user_id, 'for the user who pressed Test');
        $this->assertSame('project-portfolio', $records[0]->source);
        $this->assertNull($records[0]->conversation_id, 'no conversation');

        $this->assertSame($before, $this->untouched(), 'the setting, ledger, lanes and projects are untouched');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function an_unsaved_selection_is_tested_without_saving_it(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $this->actingAs($this->user)->putJson($this->api('/settings/analysis-model'), [
            'server_id' => (string) $server->id,
            'model'     => self::M1,
        ])->assertStatus(200);
        $before = $this->untouched();
        $this->assertSame(self::M1, $before['settings'][0]['model'] ?? null, 'premise: M1 is saved');

        $this->requestTest($server, self::M2)->assertStatus(202);
        $this->workQueueOnce();

        $this->assertSame([self::M2], array_column($s->requests(), 'model'), 'the unsaved selection was tested');
        $this->assertSame('succeeded', $this->testResult()['state']);
        $this->assertSame($before, $this->untouched(), 'the saved choice is unchanged');
    }

    #[Test]
    public function a_test_with_no_saved_choice_leaves_the_node_unset(): void
    {
        [, $server] = $this->chosen(ModelStandIn::ok('OK'));

        $this->requestTest($server, self::M2)->assertStatus(202);
        $this->workQueueOnce();

        $this->assertSame('succeeded', $this->testResult()['state']);
        $this->assertSame(0, DB::table('project_portfolio_settings')->whereNotNull('server_id')->count(), 'nothing was saved');
    }

    #[Test]
    public function a_test_is_refused_like_a_save(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));

        $refused = $this->requestTest($server, 'not-listed-model');

        $refused->assertStatus(422);
        $this->assertSame(
            ['reason' => 'model_not_listed', 'message' => 'That model is not listed on the chosen server. Refresh the server\'s model list in the assistant\'s settings.'],
            $refused->json()
        );
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame(0, DB::table('project_portfolio_model_tests')->count(), 'no test row');
        $this->assertSame([], $s->requests());
    }

    // --- one at a time, re-delivery ---

    #[Test]
    public function a_second_test_while_one_is_queued_or_running_is_refused(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $this->requestTest($server, self::M2)->assertStatus(202);

        $second = $this->requestTest($server, self::M1);
        $second->assertStatus(409);
        $this->assertSame(self::IN_PROGRESS, $second->json());
        $this->assertSame(1, DB::table('jobs')->count(), 'the refused test queued nothing');
        $this->assertSame(self::M2, $this->testResult()['model'], 'the queued test is unchanged');

        // The same row while its job is running (as the job's claim leaves it).
        DB::table('project_portfolio_model_tests')->update(['state' => 'running', 'token' => null, 'started_at' => Carbon::now()]);
        $third = $this->requestTest($server, self::M1);
        $third->assertStatus(409);
        $this->assertSame(self::IN_PROGRESS, $third->json());
        $this->assertSame([], $s->requests());
    }

    #[Test]
    public function another_users_test_does_not_block_mine_and_each_sees_only_their_own(): void
    {
        [, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $other = $this->makeUser();

        $this->assertNull($this->testResult(), 'before any test: null');

        $this->requestTest($server, self::M2)->assertStatus(202);
        $this->assertNull($this->testResult($other), "another user does not see my test");

        $this->requestTest($server, self::M1, $other)->assertStatus(202);
        $this->assertSame(self::M2, $this->testResult()['model'], 'mine');
        $this->assertSame(self::M1, $this->testResult($other)['model'], 'theirs');
    }

    #[Test]
    public function a_copied_job_sends_one_request(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $this->requestTest($server, self::M2)->assertStatus(202);

        $job = (array) DB::table('jobs')->first();
        unset($job['id']);
        DB::table('jobs')->insert($job);
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: the job is queued twice');

        $this->workQueueOnce();
        $this->workQueueOnce();

        $this->assertSame(0, DB::table('jobs')->count(), 'both deliveries were taken');
        $this->assertCount(1, $s->requests(), 'one request');
        $this->assertSame('succeeded', $this->testResult()['state']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_second_attempt_of_the_job_does_nothing(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $this->requestTest($server, self::M2)->assertStatus(202);

        // The worker that took it first died: this delivery is attempt 2.
        DB::table('jobs')->update(['attempts' => 1]);
        $this->workQueueOnce();

        $this->assertSame([], $s->requests(), 'nothing sent');
        $this->assertSame('queued', $this->testResult()['state'], 'the test is left as it was');
        $this->assertSame(0, DB::table('jobs')->count(), 'the job ended');
        $this->assertNoFailedJobs();
    }

    // --- failures, each through the real path ---

    #[Test]
    public function an_unreachable_server_is_reported_in_its_sentence(): void
    {
        $s = $this->standIn();
        $server = $s->register('S', [self::M1, self::M2], ModelStandIn::closedPortUrl());

        $result = $this->runTest($server, self::M2);

        $this->assertFailedWith('The model server could not be reached.', $result, $s, $server);
    }

    #[Test]
    public function a_server_error_is_reported_without_the_token_host_or_body(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::status(500, 'rejected key {authorization} at host {host} '.str_repeat('body-text ', 500)));

        $result = $this->runTest($server, self::M2);

        $this->assertFailedWith('The model server refused or failed the request (HTTP 500).', $result, $s, $server);
        $this->assertCount(1, $s->requests(), 'asked once, no retry');
    }

    #[Test]
    public function a_server_that_does_not_answer_in_time_is_reported(): void
    {
        config(['llm-client.providers.openai.timeout' => 1]);
        [$s, $server] = $this->chosen(ModelStandIn::delay(3, 'too late'));

        $result = $this->runTest($server, self::M2);

        $this->assertFailedWith('The model server did not answer in time.', $result, $s, $server);
    }

    #[Test]
    public function an_empty_answer_is_reported_as_unusable(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::empty());

        $result = $this->runTest($server, self::M2);

        $this->assertFailedWith('The model server\'s answer could not be used.', $result, $s, $server);
    }

    #[Test]
    public function an_answer_with_only_reasoning_has_no_usable_text(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::think('I should say OK.'));

        $result = $this->runTest($server, self::M2);

        $this->assertFailedWith('The model\'s answer had no usable text.', $result, $s, $server);
        $this->assertCount(1, $s->requests(), 'the request was sent');
    }

    #[Test]
    public function a_reached_stop_mode_ceiling_sends_nothing_and_records_no_usage(): void
    {
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));

        // One input token costs 0.10, so a first answered test (120 prompt
        // tokens) spends 12.00, past a 5.00 stop-mode ceiling.
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::M2,
            ['reused_input_rate' => '0.00000000', 'fresh_input_rate' => '100000.00000000', 'output_rate' => '0.00000000'],
            Carbon::now()->subHour(),
        );
        $first = $this->runTest($server, self::M2);
        $this->assertSame('succeeded', $first['state'], 'premise: the first test spent');
        $this->app->make(SpendingCeilingService::class)->upsert(BudgetScope::User, (string) $this->user->id, [
            'amount'           => '5.00',
            'period_type'      => 'day',
            'enforcement_mode' => 'stop',
        ]);
        $usage = DB::table('usage_records')->count();
        $sent = count($s->requests());

        $result = $this->runTest($server, self::M2);

        $this->assertFailedWith('A spending limit has been reached, so the request was not sent.', $result, $s, $server);
        $this->assertCount($sent, $s->requests(), 'nothing was sent');
        $this->assertSame($usage, DB::table('usage_records')->count(), 'no usage record for the refused test');
    }

    // --- abandoned ---

    #[Test]
    public function a_queued_test_past_its_bound_is_abandoned_and_a_new_one_is_allowed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'UTC'));
        [$s, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $this->requestTest($server, self::M1)->assertStatus(202);
        $pending = (int) config('project-portfolio.queued_pending_seconds');
        $this->assertSame(900, $pending, 'premise: the default bound');

        Carbon::setTestNow(Carbon::now()->addSeconds($pending - 1));
        $this->assertSame('queued', $this->testResult()['state'], 'still queued inside its bound');
        $this->requestTest($server, self::M2)->assertStatus(409);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $abandoned = $this->testResult();
        $this->assertSame('abandoned', $abandoned['state']);
        $this->assertSame(self::ABANDONED, $abandoned['message']);

        $this->requestTest($server, self::M2)->assertStatus(202);

        // The lost job turns up after all, then the new one runs.
        $this->workQueueOnce();
        $this->workQueueOnce();

        $this->assertSame([self::M2], array_column($s->requests(), 'model'), 'only the new test was sent');
        $this->assertSame('succeeded', $this->testResult()['state']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_running_test_past_its_lease_is_abandoned_and_a_new_one_is_allowed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'UTC'));
        [, $server] = $this->chosen(ModelStandIn::ok('OK'));
        $this->requestTest($server, self::M1)->assertStatus(202);
        // The job claimed it and its worker died.
        DB::table('jobs')->delete();
        DB::table('project_portfolio_model_tests')->update(['state' => 'running', 'token' => null, 'started_at' => Carbon::now()]);

        $lease = RequestBound::leaseSeconds();
        Carbon::setTestNow(Carbon::now()->addSeconds($lease - 1));
        $this->assertSame('running', $this->testResult()['state'], 'still running inside its lease');
        $this->requestTest($server, self::M2)->assertStatus(409);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $abandoned = $this->testResult();
        $this->assertSame('abandoned', $abandoned['state']);
        $this->assertSame(self::ABANDONED, $abandoned['message']);

        $this->requestTest($server, self::M2)->assertStatus(202);
        $this->workQueueOnce();
        $this->assertSame('succeeded', $this->testResult()['state']);
    }

    // --- helpers ---

    private function standIn(): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->standIns[] = $standIn;

        return $standIn;
    }

    /** @return array{0: ModelStandIn, 1: Server} a stand-in S with M1 and M2, answering $answer */
    private function chosen(array $answer): array
    {
        $s = $this->standIn();
        $server = $s->register('S', [self::M1, self::M2]);
        $s->answer($answer);

        return [$s, $server];
    }

    private function requestTest(Server $server, string $model, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ]);
    }

    /** @return array<string, mixed>|null the caller's latest test (GET, 200) */
    private function testResult(?User $user = null): ?array
    {
        $response = $this->actingAs($user ?? $this->user)->getJson($this->api('/settings/analysis-model/test'));
        $response->assertStatus(200);

        if (trim((string) $response->getContent()) === 'null') {
            return null;
        }

        $body = $response->json();
        $this->assertIsArray($body, 'a test object or the JSON null');
        $this->assertEqualsCanonicalizing(self::TEST_KEYS, array_keys($body));

        return $body;
    }

    /** POST the test, run its job, and return the result read back over HTTP. */
    private function runTest(Server $server, string $model): array
    {
        $this->requestTest($server, $model)->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $result = $this->testResult();
        $this->assertNotNull($result, 'the test is shown');

        return $result;
    }

    /** @param array<string, mixed> $result */
    private function assertFailedWith(string $sentence, array $result, ModelStandIn $s, Server $server): void
    {
        $this->assertSame('failed', $result['state']);
        $this->assertSame($sentence, $result['message'], 'the fixed sentence, exactly');
        $this->assertNotNull($result['finished_at']);

        $stored = DB::table('project_portfolio_model_tests')->where('user_id', (string) $this->user->id)->value('reason');
        $this->assertSame($sentence, $stored, 'the stored reason');

        foreach ([$sentence, (string) $stored] as $text) {
            $this->assertLessThanOrEqual(255, mb_strlen($text));
            foreach ([ModelStandIn::TOKEN, 'secret', 'SECRET', 'user:', $s->hostPort(), 'rejected key', 'body-text', (string) $server->id] as $leak) {
                $this->assertStringNotContainsString($leak, $text, "no {$leak} in the sentence");
            }
        }

        $this->assertSame([], $this->untouched()['settings'], 'the setting is untouched');
    }

    /** @return array<string, mixed> what a test must never change */
    private function untouched(): array
    {
        $rows = fn (string $table) => DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
        $projects = $rows('project_portfolio_projects');
        $this->assertNotEmpty($projects, 'premise: a project exists');

        return [
            'settings'  => $rows('project_portfolio_settings'),
            'lanes'     => $rows('project_portfolio_describe_lanes'),
            'ledger'    => $rows('project_portfolio_description_requests'),
            'projects'  => $projects,
            'locations' => $rows('project_portfolio_locations'),
        ];
    }
}
