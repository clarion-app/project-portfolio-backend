<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Only the chosen server is ever asked. A decoy server D is registered and
 * assigned to every conversation role, for the user and for the
 * installation; through the describe run and through Test, whether the
 * model is unset, the chosen server deleted, renamed, unreachable, slow,
 * failing or giving an unusable answer, D's request log stays empty. A
 * model the server no longer lists is still asked for on that server. A
 * redirect the chosen server itself issues is followed as llm-client
 * follows it for conversation work: a 302 reaches its target as a
 * bodyless GET, a 307 with the request body.
 */
class ExactTargetTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private const README_MARKER = 'README-MARKER-exact-9b41';

    private const MODEL = 'model-one';

    private ProjectFixtures $fixtures;

    private User $owner;

    private string $projectId;

    private ModelStandIn $decoy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

        $this->owner = $this->makeUser();
        $dir = $this->fixtures->plainDir('target');
        file_put_contents($dir.'/README.md', 'The exact-target project. '.self::README_MARKER."\n");
        $this->projectId = $this->addAndCheck($dir, $this->owner);

        $this->decoy = $this->standIn();
        $this->decoy->register('Decoy D', ['decoy-model']);
        $this->decoy->assignToEveryRole((string) $this->owner->id);
        $this->decoy->answer(ModelStandIn::ok('The decoy answered.'));
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function unset_asks_no_server(): void
    {
        $s = $this->standIn();
        $s->register('S', [self::MODEL]);

        $this->assertSame('no_model', $this->describeAndWork());

        $response = $this->actingAs($this->owner)->postJson($this->api('/settings/analysis-model/test'), []);
        $response->assertStatus(422);
        $this->assertSame('invalid', $response->json('reason'));
        $this->assertSame(0, DB::table('jobs')->count(), 'no test is queued');

        $this->assertSame([], $s->requests(), 'no request to S');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_deleted_server_is_gone_and_asks_no_server(): void
    {
        [$s, $server] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $server->delete();

        $this->assertSame('no_model', $this->describeAndWork(), 'no run without a live server');

        $settings = $this->settings();
        $this->assertFalse($settings['setting']['server_exists'] ?? null, 'Settings says the server is gone');
        $this->assertArrayHasKey('server_name', $settings['setting']);
        $this->assertNull($settings['setting']['server_name'], 'no name for a gone server');
        $shown = $this->shownProject($this->projectId);
        $this->assertSame(['code' => 'server_gone', 'message' => self::reasonSentences()['server_gone']], $shown['summary_pending_reason']);

        $test = $this->requestTest($server, self::MODEL);
        $test->assertStatus(422);
        $this->assertSame('unknown_server', $test->json('reason'));
        $this->assertSame(0, DB::table('jobs')->count(), 'no test is queued');

        $this->assertSame([], $s->requests(), 'no request to the deleted server');
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_renamed_server_is_still_the_one_asked(): void
    {
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('Written by the renamed server.')], self::MODEL, [self::MODEL]);
        $server->update(['name' => 'Renamed S']);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame('Written by the renamed server.', $this->projectRow($this->projectId)['description']);
        $this->assertSame('Renamed S', $this->settings()['setting']['server_name'] ?? null);

        $this->assertSame('succeeded', $this->runTest($server)['state']);

        $this->assertSame([self::MODEL, self::MODEL], array_column($s->requests(), 'model'), 'the description and the test both reach S');
        $this->assertDecoyUntouched();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function failures(): array
    {
        return [
            'unreachable' => ['unreachable', 'The model server could not be reached.'],
            'timed out'   => ['timed_out', 'The model server did not answer in time.'],
            'HTTP 500'    => ['server_error', 'The model server refused or failed the request (HTTP 500).'],
            'unusable'    => ['unusable', 'The model server\'s answer could not be used.'],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failing_server_is_asked_alone(string $failure, string $sentence): void
    {
        $s = $this->standIn();
        if ($failure === 'unreachable') {
            $server = $s->register('S', [self::MODEL], ModelStandIn::closedPortUrl());
        } else {
            $server = $s->register('S', [self::MODEL]);
            $s->answer(match ($failure) {
                'timed_out'    => ModelStandIn::delay(3),
                'server_error' => ModelStandIn::status(500),
                default        => ModelStandIn::empty(),
            });
        }
        if ($failure === 'timed_out') {
            config(['llm-client.providers.openai.timeout' => 1]);
        }
        $this->chooseModel($server, self::MODEL, $this->owner);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame($sentence, $this->locationRow($this->projectId)['describe_reason'], 'the describe run failed on S');

        if ($failure === 'timed_out') {
            // The stand-in answers one request at a time: let the late
            // answer to the describe request finish before the test asks.
            $this->waitUntilAnswered($s);
        }
        $test = $this->runTest($server);
        $this->assertSame('failed', $test['state']);
        $this->assertSame($sentence, $test['message'], 'the test failed on S');

        if ($failure !== 'unreachable') {
            $this->assertCount(2, $s->requests(), 'S was asked once by each');
        }
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_model_no_longer_listed_is_still_asked_for_on_the_chosen_server(): void
    {
        [$s, $server] = $this->chosenStandIn([ModelStandIn::status(404, 'no such model')], self::MODEL, [self::MODEL, 'model-two']);
        LanguageModel::query()->where('server_id', $server->id)->where('name', self::MODEL)->delete();

        $this->assertFalse($this->settings()['setting']['model_listed'] ?? null, 'Settings says the model is not listed');

        $this->assertSame('queued', $this->describeAndWork());

        $requests = $s->requests();
        $this->assertCount(1, $requests, 'the request still goes to S');
        $this->assertSame(self::MODEL, $requests[0]['model'], 'for the chosen model');
        $this->assertSame('The model server refused or failed the request (HTTP 404).', $this->locationRow($this->projectId)['describe_reason']);
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_302_from_the_chosen_server_reaches_its_target_as_a_bodyless_get(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::redirect(302, $this->decoy->url().'/v1/chat/completions')], self::MODEL, [self::MODEL]);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $this->assertCount(1, $s->requests(), 'S was asked once');
        $followed = $this->decoy->requests();
        $this->assertCount(1, $followed, 'the redirect was followed once');
        $this->assertSame('GET', $followed[0]['method'], 'a 302 becomes a GET');
        $this->assertSame(0, $followed[0]['body_length'], 'with no body');
        $this->assertNull($followed[0]['messages'], 'and no material');
        $this->assertStringNotContainsString(self::README_MARKER, (string) json_encode($followed));
    }

    #[Test]
    public function a_307_from_the_chosen_server_reaches_its_target_with_the_request_body(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::redirect(307, $this->decoy->url().'/v1/chat/completions')], self::MODEL, [self::MODEL]);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $this->assertCount(1, $s->requests(), 'S was asked once');
        $followed = $this->decoy->requests();
        $this->assertCount(1, $followed, 'the redirect was followed once');
        $this->assertSame('POST', $followed[0]['method'], 'a 307 keeps the method');
        $this->assertSame(self::MODEL, $followed[0]['model']);
        $this->assertStringContainsString(self::README_MARKER, self::requestText($followed[0]), 'and the body with the material');
    }

    // ------------------------------------------------------------------

    /** Wait (up to 10 s) until every request $standIn received has been answered. */
    private function waitUntilAnswered(ModelStandIn $standIn): void
    {
        $deadline = microtime(true) + 10.0;
        while (in_array(null, array_column($standIn->requests(), 'ended_at'), true) && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertNotContains(null, array_column($standIn->requests(), 'ended_at'), 'the stand-in finished its late answer');
    }

    private function assertDecoyUntouched(): void
    {
        $this->assertSame([], $this->decoy->requests(), 'the server assigned to every role is never asked');
    }

    /** @return array<string, mixed> GET settings/analysis-model (200) */
    private function settings(): array
    {
        $response = $this->actingAs($this->owner)->getJson($this->api('/settings/analysis-model'));
        $response->assertStatus(200);

        return $response->json();
    }

    private function requestTest(Server $server, string $model): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ]);
    }

    /** POST a test of $server and the model, run its job and read the result back. */
    private function runTest(Server $server): array
    {
        $this->requestTest($server, self::MODEL)->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $response = $this->actingAs($this->owner)->getJson($this->api('/settings/analysis-model/test'));
        $response->assertStatus(200);
        $result = $response->json();
        $this->assertIsArray($result, 'the test is shown');

        return $result;
    }
}
