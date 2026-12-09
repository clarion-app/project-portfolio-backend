<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The failure text a project shows comes from the real failure path: a
 * server address with credentials in it, a 500 whose body echoes the bearer
 * token, the Host and 5,000 characters, a closed port, a slow server, a
 * reached spending ceiling. What is stored and what the API shows is the
 * contract's fixed sentence, at most 255 characters, with no token, no
 * credentials, no address and no body text. A server failure ends the run
 * (no second request); a ceiling stops only its owner's projects and is not
 * counted.
 */
class FailureTextTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private const MODEL = 'model-one';

    private const SPENDING = 'A spending limit has been reached, so the request was not sent.';

    private ProjectFixtures $fixtures;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->start = Carbon::parse('2026-12-09 12:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function serverFailures(): array
    {
        return [
            'credentials in the address' => ['credentials', 'The model server refused or failed the request (HTTP 500).'],
            'HTTP 500 echoing secrets'   => ['server_error', 'The model server refused or failed the request (HTTP 500).'],
            'unreachable'                => ['unreachable', 'The model server could not be reached.'],
            'timed out'                  => ['timed_out', 'The model server did not answer in time.'],
        ];
    }

    #[Test]
    #[DataProvider('serverFailures')]
    public function a_server_failure_is_shown_in_its_fixed_sentence_and_ends_the_run(string $failure, string $sentence): void
    {
        $first = $this->project('first');
        Carbon::setTestNow($this->start->copy()->addSecond());
        $second = $this->project('second');

        $s = $this->standIn();
        $url = match ($failure) {
            'credentials' => $s->credentialedUrl(),
            'unreachable' => ModelStandIn::closedPortUrl(),
            default       => null,
        };
        $server = $s->register('S', [self::MODEL], $url);
        $s->answer($failure === 'timed_out'
            ? ModelStandIn::delay(3)
            : ModelStandIn::status(500, 'rejected key {authorization} at host {host} user:secret '.str_repeat('body-text ', 500)));
        if ($failure === 'timed_out') {
            config(['llm-client.providers.openai.timeout' => 1]);
        }
        $this->chooseModel($server, self::MODEL);

        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $stored = (string) $this->locationRow($first)['describe_reason'];
        $this->assertSame($sentence, $stored, 'the stored reason is the fixed sentence');
        $shown = $this->shownProject($first)['summary_pending_reason'];
        $this->assertSame(['code' => 'last_failed', 'message' => $sentence], $shown, 'the API shows the same sentence');
        foreach ([$stored, (string) $shown['message']] as $text) {
            $this->assertSecretFree($text, $s, $server);
            $this->assertStringNotContainsString('body-text', $text);
        }

        // The run ended on the failure: the second project was never tried.
        $this->assertSame('server_failed', $this->lane()['run_end_reason']);
        $this->assertNull($this->locationRow($second)['describe_attempted_at'], 'no second attempt in the run');
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->count(), 'one request, counted');
        if ($failure !== 'unreachable') {
            $this->assertCount(1, $s->requests(), 'no second request in the run');
        }
    }

    #[Test]
    public function a_reached_ceiling_stops_only_its_owners_projects_and_is_not_counted(): void
    {
        $ownerA = $this->makeUser();
        $ownerB = $this->makeUser();
        $projectA = $this->project('owner-a', $ownerA);
        Carbon::setTestNow($this->start->copy()->addSecond());
        $projectB = $this->project('owner-b', $ownerB);

        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('Described for B.')], self::MODEL, [self::MODEL]);

        // A spends past a stop-mode ceiling with one real Test (one input
        // token costs 0.10, the answer counts 120 prompt tokens: 12.00).
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::MODEL,
            ['reused_input_rate' => '0.00000000', 'fresh_input_rate' => '100000.00000000', 'output_rate' => '0.00000000'],
            Carbon::now()->subHour(),
        );
        $this->spendAs($ownerA, $server);
        $this->app->make(SpendingCeilingService::class)->upsert(BudgetScope::User, (string) $ownerA->id, [
            'amount'           => '5.00',
            'period_type'      => 'day',
            'enforcement_mode' => 'stop',
        ]);
        $sentBefore = count($s->requests());

        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $this->assertSame(self::SPENDING, $this->locationRow($projectA)['describe_reason']);
        $shownA = $this->shownProject($projectA, $ownerA);
        $this->assertNull($shownA['description']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::SPENDING], $shownA['summary_pending_reason']);
        $this->assertSecretFree(self::SPENDING, $s, $server);

        $this->assertSame('Described for B.', $this->shownProject($projectB, $ownerB)['description']['text'] ?? null, 'B is described in the same run');
        $this->assertCount($sentBefore + 1, $s->requests(), 'only B\'s request was sent');
        $this->assertSame(
            [$projectB],
            DB::table('project_portfolio_description_requests')->pluck('project_id')->map(fn ($id) => (string) $id)->all(),
            'the refused request is not counted'
        );
    }

    // ------------------------------------------------------------------

    /** A checked plain project with a README, owned by $owner (or a fresh user). */
    private function project(string $name, ?User $owner = null): string
    {
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} project.\n");

        return $this->addAndCheck($dir, $owner);
    }

    /** One answered Test as $user, so $user has spent. */
    private function spendAs(User $user, Server $server): void
    {
        $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => self::MODEL,
        ])->assertStatus(202);
        $this->workQueueOnce();

        $response = $this->actingAs($user)->getJson($this->api('/settings/analysis-model/test'));
        $this->assertSame('succeeded', $response->json('state'), 'premise: the test spent');
        $this->assertSame(1, DB::table('usage_records')->where('user_id', (string) $user->id)->count(), 'premise: A has usage');
    }
}
