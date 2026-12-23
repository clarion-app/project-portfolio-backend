<?php

namespace Tests\Feature\Upgrade;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\ProjectPortfolio\Http\Controllers\AnalysisSettingsController;
use ClarionApp\ProjectPortfolio\Http\Controllers\ProjectController;
use ClarionApp\ProjectPortfolio\Jobs\TestAnalysisModelJob;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * A model test's id reaches the browser and the queue, so it must not be
 * the way in: the answered id is the row's own random version 4 id, no
 * route takes a test id, a user only ever sees their own test, and the
 * test job acts only with the row's id and its matching token while the
 * row is queued. A test row stored with a framework-made (COMB) id, as
 * captured on Laravel 11, runs and finishes as a natively created one.
 */
class ModelTestIdsTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    /** The queue the hand-made job copies go on, apart from the real test's own job. */
    private const FORGED_QUEUE = 'forged-model-tests';

    private ModelStandIn $standIn;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(UpgradeFixtures::captureInstant());
        [$this->standIn, $this->server] = $this->chosenStandIn([], 'model-one', ['model-one']);
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function the_answered_id_is_the_rows_random_id_and_the_queued_job_carries_it_with_the_rows_token(): void
    {
        $user = $this->makeUser();

        $response = $this->requestTest($user);

        $response->assertStatus(202);
        $row = $this->testRowOf($user);
        $id = (string) $response->json('id');
        $this->assertSame((string) $row->id, $id, 'the answered id is the row\'s id');
        $this->assertSame(4, UuidShape::versionNibble($id), 'a version 4 id');
        $this->assertTrue(UuidShape::hasRfc4122Variant($id), 'with the RFC 4122 variant');
        $this->assertTrue(UuidShape::hasNoTimePrefix($id, microtime(true)), 'with no time in its first 48 bits');

        $jobs = $this->queuedJobPayloads();
        $this->assertCount(1, $jobs, 'one job is queued');
        $job = unserialize($jobs[0]['data']['command']);
        $this->assertInstanceOf(TestAnalysisModelJob::class, $job, 'the test job');
        $this->assertSame($id, $job->testId, 'the job carries the answered id');
        $this->assertSame((string) $row->token, $job->token, 'the job carries the row\'s token');
        $this->assertNotSame($id, $job->token, 'premise: the token is not the id');
    }

    #[Test]
    public function no_route_takes_a_model_test_id(): void
    {
        $routes = array_filter(
            Route::getRoutes()->getRoutes(),
            static fn ($route): bool => str_starts_with((string) $route->getControllerClass(), 'ClarionApp\\ProjectPortfolio\\'),
        );
        $this->assertGreaterThan(20, count($routes), 'premise: the package\'s routes are registered');

        $testRoutes = 0;
        foreach ($routes as $route) {
            $where = implode('|', $route->methods()).' '.$route->uri();
            if ($route->getControllerClass() === AnalysisSettingsController::class) {
                $this->assertSame([], $route->parameterNames(), "{$where} takes no parameter");
                $testRoutes++;
            }
            foreach ($route->parameterNames() as $name) {
                $this->assertContains($name, ['id', 'setting', 'key'], "{$where}: only a project id, a setting name or a location key is taken");
                if ($name === 'id') {
                    $this->assertSame(ProjectController::class, $route->getControllerClass(), "{$where}: an {id} is a project's");
                }
            }
        }
        $this->assertGreaterThanOrEqual(5, $testRoutes, 'premise: the analysis model routes, the two test routes among them, were seen');
    }

    #[Test]
    public function another_user_sees_only_their_own_test_or_null_even_when_naming_the_first_users_id(): void
    {
        $first = $this->makeUser();
        $firstId = (string) $this->requestTest($first)->assertStatus(202)->json('id');
        $other = $this->makeUser();

        $this->assertSame('null', $this->actingAs($other)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200)->getContent(), 'no test of their own: null');
        $this->assertSame('null', $this->actingAs($other)->getJson($this->api('/settings/analysis-model/test?id='.$firstId))->assertStatus(200)->getContent(), 'naming the first user\'s id changes nothing');

        $otherId = (string) $this->requestTest($other)->assertStatus(202)->json('id');
        $this->assertNotSame($firstId, $otherId, 'premise: a test of their own');
        foreach (['', '?id='.$firstId] as $query) {
            $shown = $this->actingAs($other)->getJson($this->api('/settings/analysis-model/test'.$query))->assertStatus(200)->json();
            $this->assertSame($otherId, $shown['id'] ?? null, "their own test is shown ({$query})");
        }
        $this->assertSame($firstId, $this->actingAs($first)->getJson($this->api('/settings/analysis-model/test'))->json('id'), 'the first user still sees theirs');
    }

    #[Test]
    public function a_job_with_a_wrong_token_or_a_neighbouring_id_changes_nothing_and_asks_no_model(): void
    {
        $user = $this->makeUser();
        $id = (string) $this->requestTest($user)->assertStatus(202)->json('id');
        $token = (string) $this->testRowOf($user)->token;
        $last = hexdec(substr($id, -1));
        $neighbour = substr($id, 0, -1).dechex($last === 15 ? 14 : $last + 1);
        $before = $this->allTestRows();

        TestAnalysisModelJob::dispatch($id, (string) Str::uuid())->onQueue(self::FORGED_QUEUE);
        TestAnalysisModelJob::dispatch($neighbour, $token)->onQueue(self::FORGED_QUEUE);
        $this->workForged();
        $this->workForged();

        $this->assertSame(0, DB::table('jobs')->where('queue', self::FORGED_QUEUE)->count(), 'premise: both copies were worked');
        $this->assertEquals($before, $this->allTestRows(), 'no row changed');
        $this->assertSame([], $this->standIn->requests(), 'no model request was made');
        $this->assertNoFailedJobs();

        // The row was claimable all along: its own job runs it.
        $this->workQueueOnce();
        $this->assertSame(ModelTest::SUCCEEDED, $this->testRowOf($user)->state, 'premise: the real job runs the test');
        $this->assertCount(1, $this->standIn->requests(), 'premise: the real job asks the model once');
    }

    #[Test]
    public function a_test_row_stored_with_a_laravel_11_comb_id_runs_and_finishes_as_a_native_one(): void
    {
        $native = $this->makeUser();
        $this->requestTest($native)->assertStatus(202);
        $this->workQueueOnce();

        $legacy = $this->makeUser();
        $fixture = UpgradeFixtures::load('legacy-ids.json')['model_test'];
        $row = $fixture['hand_set']['row'];
        $this->assertSame($fixture['id'], $row['id'], 'premise: the row carries the generator\'s id');
        $this->assertSame(ModelTest::QUEUED, $row['state'], 'premise: the row is queued');
        // The captured server and user existed only where the fixture was made.
        $row['server_id'] = (string) $this->server->id;
        $row['user_id'] = (string) $legacy->id;
        DB::table('project_portfolio_model_tests')->insert($row);
        TestAnalysisModelJob::dispatch($row['id'], $row['token']);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertCount(2, $this->standIn->requests(), 'premise: each test asked the model once');

        $nativeRow = (array) $this->testRowOf($native);
        $legacyRow = (array) $this->testRowOf($legacy);
        $this->assertSame($row['id'], $legacyRow['id'], 'the stored id is kept');
        foreach (['state', 'token', 'queued_at', 'started_at', 'finished_at', 'reason', 'model', 'server_id'] as $column) {
            $this->assertSame($nativeRow[$column], $legacyRow[$column], "{$column} as a native test's");
        }
        $this->assertSame(ModelTest::SUCCEEDED, $legacyRow['state'], 'the test succeeded');

        $nativeShown = $this->actingAs($native)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200)->json();
        $legacyShown = $this->actingAs($legacy)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200)->json();
        $this->assertSame($row['id'], $legacyShown['id'], 'the answered id is the stored one');
        unset($nativeShown['id'], $legacyShown['id']);
        $this->assertSame($nativeShown, $legacyShown, 'answered as a native test is');
    }

    private function requestTest(User $user): TestResponse
    {
        return $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $this->server->id,
            'model'     => 'model-one',
        ]);
    }

    private function testRowOf(User $user): \stdClass
    {
        $row = DB::table('project_portfolio_model_tests')->where('user_id', (string) $user->id)->first();
        $this->assertNotNull($row, 'the user has a test row');

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function allTestRows(): array
    {
        return DB::table('project_portfolio_model_tests')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function workForged(): void
    {
        $this->app->forgetScopedInstances();
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => self::FORGED_QUEUE,
        ]);
    }
}
