<?php

namespace Tests\Feature\Assistant;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\TransientToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PassportTokens;
use Tests\Support\PortfolioOperations;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\TestCase;

/**
 * The assistant's calls are refused at the portfolio's own routes for every
 * operation it is not offered, whichever way the call got there: named by
 * its id, carried by an offered operation whose id ends in `?` or `#`, or
 * reached through dot segments the HTTP client removed. The refusal comes
 * before the request rules, the controller and any query, and changes
 * nothing. The four offered operations answer the assistant as they answer
 * the screens, without looking the token up. Screens, whatever token they
 * hold, reach all twenty-three exactly as before.
 *
 * The assistant is the owner signed in with a real Passport access token
 * named `McpToolCall`, built from its stored row as Passport's guard builds
 * it, so the token's name is really read from `oauth_access_tokens`.
 */
class AssistantRefusalTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    /** How each operation answers a screen for the valid request of bodyFor(). */
    private const SCREEN_STATUS = [
        'projectPortfolio.projects.index'       => 200,
        'projectPortfolio.projects.show'        => 200,
        'projectPortfolio.projects.changeNotes' => 200,
        'projectPortfolio.projects.check'       => 202,
        'projectPortfolio.projects.store'       => 201,
        'projectPortfolio.projects.update'      => 200,
        'projectPortfolio.projects.remove'      => 204,
        'projectPortfolio.projects.pause'       => 200,
        'projectPortfolio.projects.resume'      => 202,
        'projectPortfolio.projects.pulling'     => 200,
        'projectPortfolio.projects.pull'        => 202,
        'projectPortfolio.projects.move'        => 202,
        'projectPortfolio.settings.show'        => 200,
        'projectPortfolio.settings.update'      => 200,
        'projectPortfolio.settings.clear'       => 200,
        'projectPortfolio.settings.test'        => 202,
        'projectPortfolio.settings.testResult'  => 200,
        'projectPortfolio.nodeSettings.show'        => 200,
        'projectPortfolio.nodeSettings.update'      => 200,
        'projectPortfolio.nodeSettings.reset'       => 200,
        'projectPortfolio.nodeSettings.addLocation' => 200,
        'projectPortfolio.nodeSettings.removal'     => 200,
        'projectPortfolio.nodeSettings.removeLocation' => 200,
    ];

    /** The operations that change what is stored when a screen calls them. */
    private const SCREEN_CHANGES = [
        'projectPortfolio.projects.check',
        'projectPortfolio.projects.store',
        'projectPortfolio.projects.update',
        'projectPortfolio.projects.remove',
        'projectPortfolio.projects.pause',
        'projectPortfolio.projects.resume',
        'projectPortfolio.projects.pulling',
        'projectPortfolio.projects.pull',
        'projectPortfolio.projects.move',
        'projectPortfolio.settings.update',
        'projectPortfolio.settings.clear',
        'projectPortfolio.settings.test',
        'projectPortfolio.nodeSettings.update',
        'projectPortfolio.nodeSettings.reset',
        'projectPortfolio.nodeSettings.addLocation',
        'projectPortfolio.nodeSettings.removeLocation',
    ];

    /** The operations whose request rules refuse an empty body (422). */
    private const WITH_REQUEST_RULES = [
        'projectPortfolio.projects.store',
        'projectPortfolio.projects.update',
        'projectPortfolio.projects.pulling',
        'projectPortfolio.projects.move',
        'projectPortfolio.settings.update',
        'projectPortfolio.settings.test',
        'projectPortfolio.nodeSettings.update',
        'projectPortfolio.nodeSettings.addLocation',
    ];

    /** Every table a portfolio operation writes. */
    private const TABLES = [
        'project_portfolio_projects',
        'project_portfolio_locations',
        'project_portfolio_settings',
        'project_portfolio_node_settings',
        'project_portfolio_describe_lanes',
        'project_portfolio_description_requests',
        'project_portfolio_model_tests',
        'project_portfolio_change_notes',
        'project_portfolio_note_listings',
        'jobs',
        'failed_jobs',
    ];

    private const SAVED_MODEL = 'saved-model-one';

    private const OTHER_MODEL = 'saved-model-two';

    private PullRepoBuilder $repos;

    private User $owner;

    private string $projectId;

    private string $serverId;

    /** @var list<string> the statements that read `oauth_access_tokens` during the last call */
    private array $tokenReads = [];

    private bool $listening = false;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        PassportTokens::declareTable();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);

        DB::listen(function ($query) {
            if ($this->listening && str_contains($query->sql, PassportTokens::TABLE)) {
                $this->tokenReads[] = $query->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        try {
            Carbon::setTestNow();
            $this->stopStandIns();
            $this->repos->cleanup();
        } finally {
            parent::tearDown();
        }
    }

    // --- data ---

    /** @return array<string, array{0: string}> */
    public static function notOffered(): array
    {
        $cases = [];
        foreach (PortfolioOperations::notOfferedRows() as $row) {
            $cases[$row[0]] = [$row[0]];
        }

        return $cases;
    }

    /** @return array<string, array{0: string}> */
    public static function offered(): array
    {
        $cases = [];
        foreach (PortfolioOperations::offeredRows() as $row) {
            $cases[$row[0]] = [$row[0]];
        }

        return $cases;
    }

    /** @return array<string, array{0: string}> */
    public static function withRequestRules(): array
    {
        $cases = [];
        foreach (self::WITH_REQUEST_RULES as $id) {
            $cases[$id] = [$id];
        }

        return $cases;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function screensOnEveryOperation(): array
    {
        $cases = [];
        foreach (['a token with a random name', 'a cookie token', 'no token object'] as $screen) {
            foreach (PortfolioOperations::ROWS as $row) {
                $cases[$screen.', '.$row[0]] = [$screen, $row[0]];
            }
        }

        return $cases;
    }

    /** @return array<string, array{0: string, 1: string}> the id scan now was given, the operation the call reaches */
    public static function smuggledIds(): array
    {
        return [
            'pause?'  => ['pause?', 'projectPortfolio.projects.pause'],
            'resume#' => ['resume#', 'projectPortfolio.projects.resume'],
            'pull?'   => ['pull?', 'projectPortfolio.projects.pull'],
            'move?'   => ['move?', 'projectPortfolio.projects.move'],
        ];
    }

    // --- the assistant on the nineteen not offered ---

    #[Test]
    #[DataProvider('notOffered')]
    public function the_assistant_is_refused_every_operation_it_is_not_offered_and_nothing_changes(string $operationId): void
    {
        $this->buildWorld();
        $row = PortfolioOperations::row($operationId);
        $before = $this->snapshot();

        $response = $this->callAs('assistant', $row, $this->validBody($row));

        $this->assertRefused($response, $operationId);
        $this->assertSame($before, $this->snapshot(), $operationId.': the assistant\'s refused call must change nothing');
        $this->assertOnePrimaryKeyRead($operationId);
    }

    #[Test]
    #[DataProvider('withRequestRules')]
    public function the_assistant_is_refused_before_the_request_rules_run(string $operationId): void
    {
        $this->buildWorld();
        $row = PortfolioOperations::row($operationId);
        $before = $this->snapshot();

        // A body the operation's own rules refuse (422 for a screen).
        $response = $this->callAs('assistant', $row, []);

        $this->assertRefused($response, $operationId.' with a body its rules refuse');
        $this->assertSame($before, $this->snapshot(), $operationId.': nothing changes');
    }

    // --- the assistant on the six node settings operations ---

    /** @return array<string, array{0: string, 1: string}> each node settings operation, with a valid and with an empty body */
    public static function nodeSettingsCalls(): array
    {
        $cases = [];
        foreach (PortfolioOperations::notOfferedRows() as $row) {
            if (str_starts_with($row[0], 'projectPortfolio.nodeSettings.')) {
                foreach (['a valid body', 'an empty body'] as $body) {
                    $cases[$row[0].', '.$body] = [$row[0], $body];
                }
            }
        }

        return $cases;
    }

    /**
     * Over settings the owner saved on the screen (an interval and a second
     * allowed location, so the node's row holds values a call would change),
     * the assistant's call of each node settings operation, with the body a
     * screen sends or with no body at all, is refused before any rule or
     * writer runs, and the node's settings row stays exactly as it was.
     */
    #[Test]
    #[DataProvider('nodeSettingsCalls')]
    public function the_assistant_is_refused_each_node_settings_operation_and_the_saved_settings_stay(string $operationId, string $body): void
    {
        $this->assertCount(12, self::nodeSettingsCalls(), 'premise: six node settings operations, two bodies each');
        $this->buildWorld();
        $this->saveNodeSettingsOnTheScreen();
        $row = PortfolioOperations::row($operationId);
        $before = $this->snapshot();
        $settingsBefore = $this->nodeSettingsRows();

        $response = $this->callAs('assistant', $row, $body === 'an empty body' ? [] : $this->validBody($row));

        $this->assertRefused($response, $operationId.' with '.$body);
        $this->assertSame($settingsBefore, $this->nodeSettingsRows(), $operationId.' with '.$body.': the node\'s settings row is unchanged');
        $this->assertSame($before, $this->snapshot(), $operationId.' with '.$body.': nothing changes');
        $this->assertOnePrimaryKeyRead($operationId);

        // The same call from a screen is answered (so the refusal above is
        // the assistant's, not the request's).
        $screen = $this->callAs('a token with a random name', $row, $body === 'an empty body' ? [] : $this->validBody($row));
        $this->assertNotSame(403, $screen->status(), $operationId.' with '.$body.' from a screen: '.$screen->getContent());
    }

    #[Test]
    public function show_reaching_the_node_settings_through_dot_segments_is_refused(): void
    {
        $this->buildWorld();
        $this->saveNodeSettingsOnTheScreen();

        // show with id = "../settings/node?"
        $response = $this->sendAs('assistant', 'GET', $this->api('/settings/node'), []);

        $this->assertRefused($response, 'show with id ../settings/node?');
        foreach ([$this->repos->root(), 'saved-here', '"value":45'] as $shown) {
            $this->assertStringNotContainsString($shown, (string) $response->getContent(), 'no part of the node settings is returned');
        }
    }

    #[Test]
    public function scan_now_reaching_the_allowed_location_add_through_dot_segments_is_refused(): void
    {
        $this->buildWorld();
        $this->saveNodeSettingsOnTheScreen();
        $before = $this->snapshot();
        $settingsBefore = $this->nodeSettingsRows();

        // scan now with id = "../settings/node/allowed-locations?", carrying
        // a body the add accepts (the model may pass any body)
        $response = $this->sendAs('assistant', 'POST', $this->api('/settings/node/allowed-locations'), [
            'path'               => $this->newDirectory('added-by-the-assistant'),
            'confirm_whole_disk' => true,
        ]);

        $this->assertRefused($response, 'scan now with id ../settings/node/allowed-locations?');
        $this->assertSame($settingsBefore, $this->nodeSettingsRows(), 'the allowed locations are unchanged');
        $this->assertSame($before, $this->snapshot(), 'nothing changes');
    }

    // --- the assistant on the four offered ---

    #[Test]
    #[DataProvider('offered')]
    public function the_assistant_reaches_the_four_it_is_offered_as_the_screen_does_without_a_token_lookup(string $operationId): void
    {
        $this->buildWorld();
        $row = PortfolioOperations::row($operationId);

        $response = $this->callAs('assistant', $row, $this->validBody($row));

        $this->assertSame(self::SCREEN_STATUS[$operationId], $response->status(), $operationId.' for the assistant: '.$response->getContent());
        $this->assertNotSame('not_offered_to_assistant', $response->json('reason'), $operationId.' is offered');
        $this->assertSame([], $this->tokenReads, $operationId.': an offered operation passes without reading the token');

        if ($row[1] === 'GET') {
            $screen = $this->callAs('a token with a random name', $row, []);
            $this->assertSame($screen->json(), $response->json(), $operationId.': the assistant reads what the screen reads');
        } else {
            $this->assertSame((string) $this->projectId, (string) $response->json('id'), 'scan now answers with the project');
            $this->assertSame(1, DB::table('jobs')->count(), 'scan now queues the check, as for the screen');
        }
    }

    #[Test]
    public function scan_now_on_a_paused_project_answers_the_assistant_as_it_answers_the_screen(): void
    {
        $this->buildWorld();
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$this->projectId.'/pause'))->assertStatus(200);
        $row = PortfolioOperations::row('projectPortfolio.projects.check');

        $screen = $this->callAs('no token object', $row, []);
        $assistant = $this->callAs('assistant', $row, []);

        $this->assertSame(409, $screen->status(), 'premise: the screen is refused 409');
        $this->assertSame('paused', $screen->json('reason'), 'premise: refused as paused');
        $this->assertSame(409, $assistant->status(), $assistant->getContent());
        $this->assertSame($screen->json(), $assistant->json(), 'the assistant gets the screen\'s refusal, unchanged');
    }

    // --- a token whose name cannot be read ---

    #[Test]
    #[DataProvider('notOffered')]
    public function an_access_token_whose_name_cannot_be_read_is_refused_a_non_offered_operation_and_nothing_changes(string $operationId): void
    {
        $this->buildWorld();
        $row = PortfolioOperations::row($operationId);
        $before = $this->snapshot();

        $response = $this->sendWithUnreadableToken($row[1], $this->urlFor($row), $this->validBody($row));

        $this->assertRefused($response, $operationId.' with a token whose name cannot be read');
        $this->assertSame($before, $this->snapshot(), $operationId.': nothing changes');
    }

    #[Test]
    #[DataProvider('offered')]
    public function an_access_token_whose_name_cannot_be_read_still_reaches_an_offered_operation(string $operationId): void
    {
        $this->buildWorld();
        $row = PortfolioOperations::row($operationId);

        $response = $this->sendWithUnreadableToken($row[1], $this->urlFor($row), $this->validBody($row));

        $this->assertSame(self::SCREEN_STATUS[$operationId], $response->status(), $operationId.' with a token whose name cannot be read: '.$response->getContent());
        $this->assertNotSame('not_offered_to_assistant', $response->json('reason'), $operationId.' is offered, so the token is not read');
    }

    // --- screens ---

    #[Test]
    #[DataProvider('screensOnEveryOperation')]
    public function screens_reach_every_operation_as_before(string $screen, string $operationId): void
    {
        $this->buildWorld();
        $row = PortfolioOperations::row($operationId);
        $before = $this->snapshot();

        $response = $this->callAs($screen, $row, $this->validBody($row));

        $this->assertSame(self::SCREEN_STATUS[$operationId], $response->status(), $screen.', '.$operationId.': '.$response->getContent());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertNotSame(PortfolioOperations::REFUSAL, $body, $screen.' is not refused');
        $this->assertNotSame('not_offered_to_assistant', is_array($body) ? ($body['reason'] ?? null) : null, $screen.' is not refused');

        if (str_starts_with($operationId, 'projectPortfolio.projects.') && str_contains($row[2], '{id}')
            && ! in_array($operationId, ['projectPortfolio.projects.remove', 'projectPortfolio.projects.changeNotes'], true)) {
            $this->assertSame((string) $this->projectId, (string) $response->json('id'), $operationId.' answers with the project');
        }

        $changed = $before !== $this->snapshot();
        $this->assertSame(
            in_array($operationId, self::SCREEN_CHANGES, true),
            $changed,
            $screen.', '.$operationId.($changed ? ' changed what is stored' : ' changed nothing')
        );
    }

    // --- default deny ---

    #[Test]
    #[DataProvider('routeNames')]
    public function a_route_added_later_inside_the_group_is_refused_to_the_assistant_and_open_to_screens(?string $name): void
    {
        $this->buildWorld();
        $ran = 0;
        $groupMiddleware = Route::getRoutes()->getByName('projectPortfolio.projects.pause')?->middleware();
        $this->assertNotEmpty($groupMiddleware, 'premise: the package group\'s middleware is known');

        $route = Route::post('api/clarion-app/project-portfolio/projects/{id}/extra-op', function () use (&$ran) {
            $ran++;

            return response()->json(['ran' => true]);
        })->middleware($groupMiddleware);
        if ($name !== null) {
            $route->name($name);
        }
        Route::getRoutes()->refreshNameLookups();

        $url = $this->api('/projects/'.$this->projectId.'/extra-op');

        $assistant = $this->sendAs('assistant', 'POST', $url, []);
        $this->assertRefused($assistant, 'a route added later ('.($name ?? 'unnamed').')');
        $this->assertSame(0, $ran, 'the added route did not run for the assistant');

        $screen = $this->sendAs('a token with a random name', 'POST', $url, []);
        $this->assertSame(200, $screen->status(), $screen->getContent());
        $this->assertSame(1, $ran, 'the added route ran for the screen');
    }

    /** @return array<string, array{0: ?string}> */
    public static function routeNames(): array
    {
        return [
            'named'   => ['projectPortfolio.projects.extra'],
            'unnamed' => [null],
        ];
    }

    /**
     * A route added later that reuses an offered operation's name (a copied
     * route whose name was not changed) is offered only if its method and
     * path are that operation's too; otherwise it is refused like any other.
     */
    #[Test]
    #[DataProvider('offeredNamesOnOtherRoutes')]
    public function a_route_added_later_under_an_offered_name_with_another_method_or_path_is_refused_to_the_assistant(string $name, string $method, string $path): void
    {
        $this->buildWorld();
        $ran = 0;
        $groupMiddleware = Route::getRoutes()->getByName('projectPortfolio.projects.pause')?->middleware();
        $this->assertNotEmpty($groupMiddleware, 'premise: the package group\'s middleware is known');

        Route::match([$method], 'api/clarion-app/project-portfolio'.$path, function () use (&$ran) {
            $ran++;

            return response()->json(['ran' => true]);
        })->middleware($groupMiddleware)->name($name);
        Route::getRoutes()->refreshNameLookups();

        $url = $this->api(str_replace('{id}', $this->projectId, $path));
        $what = "{$method} {$path} named {$name}";
        $this->assertSame(
            $name,
            Route::getRoutes()->match(Request::create($url, $method))->getName(),
            'premise: the call reaches the added route'
        );

        $before = $this->snapshot();
        $assistant = $this->sendAs('assistant', $method, $url, []);
        $this->assertRefused($assistant, 'a route added later ('.$what.')');
        $this->assertSame(0, $ran, $what.': the added route did not run for the assistant');
        $this->assertSame($before, $this->snapshot(), $what.': nothing changes');

        $screen = $this->sendAs('a token with a random name', $method, $url, []);
        $this->assertSame(200, $screen->status(), $screen->getContent());
        $this->assertSame(1, $ran, $what.': the added route ran for the screen');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function offeredNamesOnOtherRoutes(): array
    {
        return [
            'show\'s name on another method, same path'      => ['projectPortfolio.projects.show', 'PUT', '/projects/{id}'],
            'scan now\'s name on another method, same path'  => ['projectPortfolio.projects.check', 'DELETE', '/projects/{id}/check'],
            'scan now\'s name on another path, same method'  => ['projectPortfolio.projects.check', 'POST', '/projects/{id}/check-all'],
            'list\'s name on another path, same method'      => ['projectPortfolio.projects.index', 'GET', '/projects-archive'],
        ];
    }

    // --- calls carried to another route ---

    #[Test]
    #[DataProvider('smuggledIds')]
    public function a_scan_now_carrying_another_operation_is_refused_at_the_route_it_reaches(string $suffix, string $reached): void
    {
        $this->buildWorld();
        if ($reached === 'projectPortfolio.projects.resume') {
            // So that a resume would show: the project is paused.
            $this->actingAs($this->owner)->postJson($this->api('/projects/'.$this->projectId.'/pause'))->assertStatus(200);
        }
        $before = $this->snapshot();

        // Scan now's path with id = "<uuid>/<suffix>", as the HTTP client
        // sends it: cut at the `?` or `#`, with scan now's (empty) body.
        $url = PortfolioOperations::pathFor(PortfolioOperations::row($reached), $this->projectId);
        $this->assertSame(
            $reached,
            Route::getRoutes()->match(Request::create($url, 'POST'))->getName(),
            'premise: the call reaches '.$reached
        );

        $response = $this->sendAs('assistant', 'POST', $url, []);

        $this->assertRefused($response, 'scan now with id <uuid>/'.$suffix);
        $this->assertSame($before, $this->snapshot(), 'scan now with id <uuid>/'.$suffix.' changes nothing');
    }

    #[Test]
    public function show_reaching_the_analysis_model_setting_through_dot_segments_is_refused(): void
    {
        $this->buildWorld();

        // show with id = "../settings/analysis-model?"
        $response = $this->sendAs('assistant', 'GET', $this->api('/settings/analysis-model'), []);

        $this->assertRefused($response, 'show with id ../settings/analysis-model?');
        $this->assertStringNotContainsString(self::SAVED_MODEL, (string) $response->getContent(), 'the setting is not returned');
        $this->assertStringNotContainsString($this->serverId, (string) $response->getContent(), 'the setting is not returned');
    }

    #[Test]
    public function scan_now_reaching_the_model_test_through_dot_segments_is_refused(): void
    {
        $this->buildWorld();
        $before = $this->snapshot();
        $this->assertSame(0, DB::table('project_portfolio_model_tests')->count(), 'premise: no model test yet');

        // scan now with id = "../settings/analysis-model/test?", carrying a
        // body the model test accepts.
        $response = $this->sendAs('assistant', 'POST', $this->api('/settings/analysis-model/test'), [
            'server_id' => $this->serverId,
            'model'     => self::SAVED_MODEL,
        ]);

        $this->assertRefused($response, 'scan now with id ../settings/analysis-model/test?');
        $this->assertSame(0, DB::table('project_portfolio_model_tests')->count(), 'no model test is started');
        $this->assertSame(0, DB::table('jobs')->count(), 'no job is queued');
        $this->assertSame($before, $this->snapshot(), 'nothing changes');
    }

    #[Test]
    public function scan_now_reaching_pause_through_dot_segments_is_refused(): void
    {
        $this->buildWorld();
        $before = $this->snapshot();

        // scan now with id = "../projects/<uuid>/pause?"
        $response = $this->sendAs('assistant', 'POST', $this->api('/projects/'.$this->projectId.'/pause'), []);

        $this->assertRefused($response, 'scan now with id ../projects/<uuid>/pause?');
        $this->assertFalse((bool) $this->projectRow($this->projectId)['paused'], 'the project is not paused');
        $this->assertSame($before, $this->snapshot(), 'nothing changes');
    }

    // --- guard order ---

    #[Test]
    public function a_request_without_sign_in_is_answered_401_on_every_operation(): void
    {
        $this->buildWorld();
        $before = $this->snapshot();
        $this->app['auth']->forgetGuards();

        foreach (PortfolioOperations::ROWS as $row) {
            $response = $this->json($row[1], $this->urlFor($row), $this->validBody($row));
            $this->assertSame(401, $response->status(), $row[0].' without sign-in: '.$response->getContent());
        }
        $this->assertSame($before, $this->snapshot(), 'nothing changes');
    }

    // --- helpers ---

    /**
     * The owner, an active git project held by this node (checked once, with
     * an upstream, so pulling applies), a model server with two models and
     * the node's analysis model saved. Nothing is queued afterwards.
     */
    private function buildWorld(): void
    {
        $this->owner = $this->makeUser();
        $bare = $this->repos->bareRemote('remote-assistant');
        $this->projectId = $this->addPullRepo($this->repos, $this->repos->clone($bare, 'assistant-clone'), $this->owner);

        $server = Server::create([
            'name'          => 'Assistant test server',
            'server_url'    => 'http://assistant-refusal.invalid:7777/v1',
            'token'         => 'sk-assistant-refusal-SECRET',
            'provider_type' => ProviderType::OpenAI->value,
        ]);
        foreach ([self::SAVED_MODEL, self::OTHER_MODEL] as $model) {
            LanguageModel::create(['name' => $model, 'server_id' => $server->id]);
        }
        $this->serverId = (string) $server->id;

        $this->actingAs($this->owner)->putJson($this->api('/settings/analysis-model'), [
            'server_id' => $this->serverId,
            'model'     => self::SAVED_MODEL,
        ])->assertStatus(200);

        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing is queued before the call under test');
        $this->assertFalse((bool) $this->projectRow($this->projectId)['paused'], 'premise: the project is active');
    }

    /**
     * A body the operation's rules accept: a new directory under the allowed
     * roots for the add and the move, the other saved model for the setting.
     *
     * @param array{0: string, 1: string, 2: string, 3: bool} $row
     * @return array<string, mixed>
     */
    private function validBody(array $row): array
    {
        return PortfolioOperations::bodyFor($row, match ($row[0]) {
            'projectPortfolio.projects.store' => ['path' => $this->newDirectory('added-here')],
            'projectPortfolio.projects.move'  => ['path' => $this->newDirectory('moved-here')],
            'projectPortfolio.nodeSettings.addLocation' => ['path' => $this->newDirectory('allowed-here')],
            'projectPortfolio.nodeSettings.update'      => ['value' => 45],
            'projectPortfolio.settings.update',
            'projectPortfolio.settings.test'  => ['server_id' => $this->serverId, 'model' => self::OTHER_MODEL],
            default                           => [],
        });
    }

    private function newDirectory(string $name): string
    {
        $dir = $this->repos->root().'/'.$name;
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /** @param array{0: string, 1: string, 2: string, 3: bool} $row */
    private function urlFor(array $row): string
    {
        return PortfolioOperations::pathFor($row, str_contains($row[2], '{id}') ? $this->projectId : null, $this->listedKey());
    }

    /** The key of the one allowed location in effect (the run root, from the configuration). */
    private function listedKey(): string
    {
        return hash('sha256', $this->repos->root());
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: bool} $row
     * @param array<string, mixed>                           $body
     */
    private function callAs(string $who, array $row, array $body): TestResponse
    {
        return $this->sendAs($who, $row[1], $this->urlFor($row), $body);
    }

    /**
     * Send one request as the owner holding the token of $who: `assistant`
     * (named `McpToolCall`), `a token with a random name` (the screens'
     * personal tokens), `a cookie token` or `no token object`. The token's
     * reads of `oauth_access_tokens` during the request are recorded.
     *
     * @param array<string, mixed> $body
     */
    private function sendAs(string $who, string $method, string $url, array $body): TestResponse
    {
        $token = match ($who) {
            'assistant'                  => PassportTokens::fromStoredRow($this->owner, PortfolioOperations::TOKEN_NAME),
            'a token with a random name' => PassportTokens::fromStoredRow($this->owner, Str::random(80)),
            'a cookie token'             => new TransientToken(),
            'no token object'            => null,
        };

        $this->tokenReads = [];
        $this->owner->withAccessToken($token);
        $this->actingAs($this->owner);
        $this->listening = true;

        try {
            return $this->json($method, $url, $body);
        } finally {
            $this->listening = false;
            $this->owner->withAccessToken(null);
        }
    }

    /**
     * Send one request as the owner holding a Passport access token built
     * from its stored row (named `McpToolCall`), after `oauth_access_tokens`
     * is dropped, so any read of the token's name fails.
     *
     * @param array<string, mixed> $body
     */
    private function sendWithUnreadableToken(string $method, string $url, array $body): TestResponse
    {
        $token = PassportTokens::fromStoredRow($this->owner, PortfolioOperations::TOKEN_NAME);
        Schema::drop(PassportTokens::TABLE);

        $this->owner->withAccessToken($token);
        $this->actingAs($this->owner);

        try {
            return $this->json($method, $url, $body);
        } finally {
            $this->owner->withAccessToken(null);
        }
    }

    private function assertRefused(TestResponse $response, string $what): void
    {
        $this->assertSame(403, $response->status(), $what.' must be refused to the assistant: '.$response->getContent());
        $this->assertSame(PortfolioOperations::REFUSAL, $response->json(), $what.': the refusal body');
    }

    private function assertOnePrimaryKeyRead(string $operationId): void
    {
        $this->assertCount(1, $this->tokenReads, $operationId.': the token is read exactly once: '.json_encode($this->tokenReads));
        $this->assertMatchesRegularExpression(
            '/^select \* from "oauth_access_tokens" where "oauth_access_tokens"\."id" = \? limit 1$/',
            $this->tokenReads[0],
            $operationId.': the one read is by primary key'
        );
    }

    /**
     * As the owner on the screen: save the scan interval and add a second
     * allowed location, so this node's settings row holds saved values.
     */
    private function saveNodeSettingsOnTheScreen(): void
    {
        $this->sendAs('a token with a random name', 'PUT', $this->api('/settings/node/scan_interval_minutes'), ['value' => 45])
            ->assertStatus(200);
        $this->sendAs('a token with a random name', 'POST', $this->api('/settings/node/allowed-locations'), ['path' => $this->newDirectory('saved-here')])
            ->assertStatus(200);

        $rows = $this->nodeSettingsRows();
        $this->assertCount(1, $rows, 'premise: this node has one settings row');
        $this->assertSame(45, (int) $rows[0]['scan_interval_minutes'], 'premise: the scan interval is saved');
        $this->assertSame(
            [$this->repos->root(), $this->repos->root().'/saved-here'],
            json_decode((string) $rows[0]['allowed_locations'], true),
            'premise: the configured location and the added one are saved'
        );
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: saving settings queues nothing');
    }

    /** @return list<array<string, mixed>> this node settings table's rows, every column as stored */
    private function nodeSettingsRows(): array
    {
        return DB::table('project_portfolio_node_settings')->orderBy('node_id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return array<string, list<array<string, mixed>>> every row of every table a portfolio operation writes */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (self::TABLES as $table) {
            $snapshot[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->sortBy(fn ($row) => json_encode($row))->values()->all();
        }

        return $snapshot;
    }
}
