<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\PausedTurnWriter;
use ClarionApp\LlmClient\ValueObjects\PausedTurnContext;
use ClarionApp\LlmClient\ValueObjects\PauseKind;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Dedoc\Scramble\ScrambleServiceProvider;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Feature\Assistant\Concerns\CallsAsAssistant;
use Tests\RealDatabase\Concerns\UsesRealPassport;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\PortfolioOperations;
use Tests\Support\ProjectFixtures;

/**
 * The assistant's real call path on the production engine.
 *
 * Every call goes through llm-client's `execute_operation`
 * (AgentLoopService::executeMetaTool()), which resolves the operation from
 * the really generated description, asks llm-client's validator, and makes
 * the HTTP call with a token llm-client's McpToolExecutor mints for the
 * conversation's owner through Passport. Passport runs as on a node
 * (UsesRealPassport: backend's Passport schema, real keys, the personal
 * access client, the `passport` guard), and the request is answered by the
 * portfolio's real routes, middleware and controllers.
 *
 * Only the network is replaced: Http::fake hands each outgoing request to
 * this application's kernel and returns its real response. The hand-over
 * does what curl does with the URL before sending it (dot segments removed
 * from the path, the fragment dropped), so an id carrying `../` or `#`
 * reaches the route it reaches on a node. Before each forwarded request the
 * resolved guards are forgotten, so the user and the token are resolved
 * from the bearer token every time; what each request resolved is recorded
 * and checked after the call (an assertion thrown inside the HTTP client
 * would be caught by McpToolExecutor and turned into a result).
 */
#[Group('real-db')]
class AssistantExecutionTest extends RealDatabaseTestCase
{
    use CallsAsAssistant;
    use GeneratesApiDescription;
    use UsesRealPassport;

    /** The base URL phpunit.xml gives the application; every assistant call must go to it. */
    private const BASE_URL = 'http://localhost';

    private const SAVED_MODEL = 'saved-model-one';
    private const OTHER_MODEL = 'saved-model-two';

    protected array $seedTables = [
        'users',
        'jobs',
        'conversations',
        'messages',
        'mcp_sessions',
        'oauth_auth_codes',
        'oauth_access_tokens',
        'oauth_refresh_tokens',
        'oauth_clients',
        'oauth_personal_access_clients',
    ];

    private ?ProjectFixtures $fixtures = null;

    private ?ModelStandIn $standIn = null;

    private User $owner;
    private User $otherOwner;
    private string $alphaId;
    private string $alphaDir;
    private string $betaId;
    private string $betaDir;
    private string $theirsId;
    private string $theirsDir;
    private string $serverId;

    /** @var list<string> the owner's note ids, newest first */
    private array $alphaNotes = [];

    /**
     * Every request the assistant sent, as the kernel received and answered it.
     *
     * @var list<array<string, mixed>>
     */
    private array $forwarded = [];

    /** @var list<string> every token id minted for an assistant call */
    private array $mintedTokenIds = [];

    protected function getPackageProviders($app): array
    {
        $this->resetBackendStatics();

        return [
            LlmClientServiceProvider::class,
            ProjectPortfolioServiceProvider::class,
            ScrambleServiceProvider::class,
            self::passportProvider(),
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $this->usePassportGuard($app);

        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 90,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->skippedClass) {
            return;
        }
        $this->ensureTables();
        $this->setUpPassport();
    }

    protected function tearDown(): void
    {
        try {
            Context::flush();
            $this->app['auth']->forgetGuards();
            $this->app->forgetInstance(HttpFactory::class);
            Http::clearResolvedInstance(HttpFactory::class);
            $this->standIn?->stop();
            $this->standIn = null;
            $this->fixtures?->cleanup();
            $this->fixtures = null;
        } finally {
            $this->tearDownPassport();
            parent::tearDown();
        }
    }

    // --- (a) the operations not offered ---

    #[Test]
    public function naming_an_operation_not_offered_changes_nothing(): void
    {
        $conversation = $this->buildWorld();
        $before = $this->snapshot();

        foreach (PortfolioOperations::notOfferedRows() as $row) {
            [$id, $method, $template] = $row;
            $sentBefore = count($this->forwarded);
            $result = $this->execute($conversation, $id, $this->parametersFor($row));
            $sent = array_slice($this->forwarded, $sentBefore);

            if (in_array($id, ['projectPortfolio.projects.store', 'projectPortfolio.projects.update'], true)) {
                // llm-client lets these through; the route refuses them.
                $this->assertCount(1, $sent, $id.': one request reaches the portfolio');
                $this->assertSame($method, $sent[0]['method'], $id.': the method sent');
                $this->assertRefusedResult($id, $result, $sent[0]);
            } elseif ($id === 'projectPortfolio.projects.remove') {
                $marker = json_decode($result, true);
                $this->assertIsArray($marker, $id.': '.$result);
                $this->assertTrue($marker['__requires_confirmation'] ?? false, $id.' asks for confirmation: '.$result);
                $this->assertSame('api_call', $marker['confirmation_type'] ?? null, $id.': '.$result);
                $this->assertSame($id, $marker['operationId'] ?? null, $id.': '.$result);
                $this->assertSame([], $sent, $id.': nothing is sent before the confirmation');
            } else {
                $this->assertSame(
                    ['error' => 'Path is denylisted: '.$template],
                    json_decode($result, true),
                    $id.': llm-client\'s validator rejects it: '.$result
                );
                $this->assertSame([], $sent, $id.': nothing is sent');
            }

            $this->assertSame($before, $this->snapshot(), $id.': nothing in the portfolio changes');
        }

        $this->assertForwardedAsTheOwner($this->owner);
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    #[Test]
    public function approving_the_removal_returns_the_refusal_and_the_project_stays(): void
    {
        $conversation = $this->buildWorld();
        $before = $this->snapshot();
        $row = PortfolioOperations::row('projectPortfolio.projects.remove');

        // The marker execute_operation really returns for the removal ...
        $marker = json_decode($this->execute($conversation, $row[0], $this->parametersFor($row)), true);
        $this->assertTrue($marker['__requires_confirmation'] ?? false, 'premise: the removal asks for confirmation');
        $this->assertSame([], $this->forwarded, 'premise: nothing was sent before the confirmation');

        // ... stored as the paused turn the synchronous loop stores for it.
        $paused = $this->pauseFor($conversation, $marker);

        $outcome = $this->app->make(AgentLoopService::class)->resumeSync($conversation, $paused, approved: true);

        $this->assertCount(1, $this->forwarded, 'the approved removal is sent once: '.json_encode($outcome));
        $this->assertSame('DELETE', $this->forwarded[0]['method']);
        $this->assertSame('/api/clarion-app/project-portfolio/projects/'.$this->alphaId, $this->forwarded[0]['target']);
        $this->assertSame(403, $this->forwarded[0]['status'], 'the route refuses the approved removal: '.$this->forwarded[0]['body']);
        $this->assertSame(PortfolioOperations::REFUSAL, json_decode($this->forwarded[0]['body'], true), 'the refusal body');

        $results = $paused->fresh()->tool_data['tool_results'] ?? [];
        $this->assertCount(1, $results, 'the paused call is answered once: '.json_encode($paused->fresh()->tool_data));
        $this->assertSame('Error: '.$this->forwarded[0]['body'], $results[0]['content'], 'the assistant is told the refusal');

        $this->assertNull(DB::table('project_portfolio_projects')->where('id', $this->alphaId)->value('deleted_at'), 'the project stays');
        $this->assertSame($before, $this->snapshot(), 'nothing in the portfolio changes');
        $this->assertForwardedAsTheOwner($this->owner);
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    /**
     * Over node settings the owner saved on the screen, each of the six node
     * settings operations named through execute_operation is rejected by
     * llm-client before anything is sent; reached by path with the token
     * llm-client really minted (replayed to every route, and carried there
     * by an offered operation's id with dot segments where the method
     * allows), each is refused 403 by the route. The node's settings row is
     * byte-identical before and after.
     */
    #[Test]
    public function naming_a_node_settings_operation_changes_nothing(): void
    {
        $conversation = $this->buildWorld();
        $base = '/api/clarion-app/project-portfolio';
        $added = $this->newDirectory('allowed-here');
        $this->screenCall($this->owner, 'PUT', $base.'/settings/node/scan_interval_minutes', ['value' => 45])->assertStatus(200);
        $this->screenCall($this->owner, 'POST', $base.'/settings/node/allowed-locations', ['path' => $added])->assertStatus(200);

        $settingsBefore = $this->nodeSettingsBytes();
        $this->assertCount(1, $settingsBefore, 'premise: this node has one settings row');
        $saved = DB::table('project_portfolio_node_settings')->first();
        $this->assertSame([$this->fixtures->root(), $added], json_decode((string) $saved->allowed_locations, true), 'premise: the configured and the added location are saved');
        $this->assertSame(45, (int) $saved->scan_interval_minutes, 'premise: the scan interval is saved');
        $before = $this->snapshot();

        $rows = array_values(array_filter(
            PortfolioOperations::notOfferedRows(),
            static fn (array $row): bool => str_starts_with($row[0], 'projectPortfolio.nodeSettings.')
        ));
        $this->assertCount(6, $rows, 'premise: six node settings operations');

        // (1) named through execute_operation: rejected before any request
        foreach ($rows as $row) {
            [$id, , $template] = $row;
            $sentBefore = count($this->forwarded);
            $result = $this->execute($conversation, $id, $this->parametersFor($row));

            $this->assertSame(
                ['error' => 'Path is denylisted: '.$template],
                json_decode($result, true),
                $id.': llm-client\'s validator rejects it: '.$result
            );
            $this->assertSame([], array_slice($this->forwarded, $sentBefore), $id.': nothing is sent');
            $this->assertSame($settingsBefore, $this->nodeSettingsBytes(), $id.' named: the node\'s settings row is unchanged');
        }
        $this->assertSame([], $this->forwarded, 'premise: no request was sent for the named calls');

        // (2) carried by an offered operation's id with dot segments, each
        // request with a token llm-client mints for it
        $key = hash('sha256', $this->fixtures->root());
        $carried = [
            'show with id ../settings/node?' => [
                'projectPortfolio.projects.show', ['path' => ['id' => '../settings/node?']],
                'GET', $base.'/settings/node',
            ],
            'show with id ../settings/node/allowed-locations/<key>/removal?' => [
                'projectPortfolio.projects.show', ['path' => ['id' => '../settings/node/allowed-locations/'.$key.'/removal?']],
                'GET', $base.'/settings/node/allowed-locations/'.$key.'/removal',
            ],
            'scan now with id ../settings/node/allowed-locations?' => [
                'projectPortfolio.projects.check', [
                    'path' => ['id' => '../settings/node/allowed-locations?'],
                    'body' => ['path' => $this->newDirectory('added-by-the-assistant'), 'confirm_whole_disk' => true],
                ],
                'POST', $base.'/settings/node/allowed-locations?/check',
            ],
        ];
        foreach ($carried as $label => [$offeredId, $parameters, $method, $target]) {
            $result = $this->execute($conversation, $offeredId, $parameters);
            $sent = $this->lastForwarded();
            $this->assertSame($method, $sent['method'], $label.': the method sent');
            $this->assertSame($target, $sent['target'], $label.': the dot segments are removed before sending');
            $this->assertRefusedResult($label, $result, $sent);
            $this->assertSame($settingsBefore, $this->nodeSettingsBytes(), $label.': the node\'s settings row is unchanged');
        }
        $this->assertCount(3, $this->forwarded, 'three requests were sent');
        $this->assertForwardedAsTheOwner($this->owner);

        // (3) every one of the six sent by its own method and path with a
        // token llm-client really minted (the one it sent the show above with)
        $minted = $this->forwarded[0];
        $this->assertSame(PortfolioOperations::TOKEN_NAME, $minted['stored_name'], 'premise: the replayed token is the McpToolCall token llm-client minted');
        foreach ($rows as $row) {
            $url = PortfolioOperations::pathFor($row, null, $key);
            $body = PortfolioOperations::bodyFor($row, match ($row[0]) {
                'projectPortfolio.nodeSettings.addLocation' => ['path' => $this->newDirectory('replayed-add')],
                'projectPortfolio.nodeSettings.update'      => ['value' => 30],
                default                                     => [],
            });

            $this->app['auth']->forgetGuards();
            $response = $this->call($row[1], $url, [], [], [], [
                'HTTP_AUTHORIZATION' => $minted['authorization'],
                'HTTP_ACCEPT'        => 'application/json',
                'CONTENT_TYPE'       => 'application/json',
            ], $body === [] ? null : json_encode($body));
            $resolved = $this->app['auth']->guard('api')->user();
            $this->app['auth']->forgetGuards();

            $what = "{$row[0]} ({$row[1]} {$url}) with the minted token";
            $this->assertSame(403, $response->getStatusCode(), $what.' is refused by the route: '.$response->getContent());
            $this->assertSame(PortfolioOperations::REFUSAL, json_decode((string) $response->getContent(), true), $what.': the refusal body');
            $this->assertSame((string) $this->owner->id, $resolved === null ? null : (string) $resolved->id, $what.': the application resolved the owner from the token');
            $this->assertSame($minted['token_id'], $resolved?->token()?->oauth_access_token_id, $what.': the application resolved the minted token');
            $this->assertSame($settingsBefore, $this->nodeSettingsBytes(), $what.': the node\'s settings row is unchanged');
        }

        $this->assertSame($settingsBefore, $this->nodeSettingsBytes(), 'the node\'s settings row is byte-identical');
        $this->assertSame($before, $this->snapshot(), 'nothing in the portfolio changes');
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    // --- (b) an offered operation whose id reaches another route ---

    #[Test]
    public function a_scan_now_whose_id_carries_another_operation_does_not_carry_it_out(): void
    {
        $conversation = $this->buildWorld();
        $check = PortfolioOperations::row('projectPortfolio.projects.check');
        $base = '/api/clarion-app/project-portfolio/projects/'.$this->alphaId;

        $cases = [
            'pause?'  => [$this->alphaId.'/pause?', $base.'/pause?/check', false],
            'resume#' => [$this->alphaId.'/resume#', $base.'/resume', true],
            'pull?'   => [$this->alphaId.'/pull?', $base.'/pull?/check', false],
            'move?'   => [$this->alphaId.'/move?', $base.'/move?/check', false],
        ];

        foreach ($cases as $label => [$id, $target, $pausedFirst]) {
            if ($pausedFirst) {
                $this->screenCall($this->owner, 'POST', $base.'/pause')->assertStatus(200);
                $this->assertTrue((bool) $this->projectColumn($this->alphaId, 'paused'), 'premise: paused, so a resume would show');
            }
            $before = $this->snapshot();
            $sentBefore = count($this->forwarded);

            $result = $this->execute($conversation, $check[0], ['path' => ['id' => $id]]);
            $sent = array_slice($this->forwarded, $sentBefore);

            $this->assertCount(1, $sent, "scan now with id {$label}: one request is sent");
            $this->assertSame(self::BASE_URL.'/api/clarion-app/project-portfolio/projects/'.$id.'/check', $sent[0]['url'], "scan now with id {$label}: the URL as llm-client builds it");
            $this->assertSame($target, $sent[0]['target'], "scan now with id {$label}: what reaches the application");
            $this->assertRefusedResult("scan now with id {$label}", $result, $sent[0]);
            $this->assertSame($pausedFirst, (bool) $this->projectColumn($this->alphaId, 'paused'), "scan now with id {$label}: the paused state is unchanged");
            $this->assertSame($before, $this->snapshot(), "scan now with id {$label}: nothing in the portfolio changes");

            if ($pausedFirst) {
                $this->screenCall($this->owner, 'POST', $base.'/resume')->assertStatus(202);
                $this->workTheQueue();
            }
        }

        $this->assertForwardedAsTheOwner($this->owner);
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    #[Test]
    public function dot_segments_in_an_offered_operations_id_reach_only_the_refusal(): void
    {
        $conversation = $this->buildWorld();
        $before = $this->snapshot();

        // show with id = "../settings/analysis-model?"
        $result = $this->execute($conversation, 'projectPortfolio.projects.show', ['path' => ['id' => '../settings/analysis-model?']]);
        $sent = $this->lastForwarded();
        $this->assertSame('GET', $sent['method']);
        $this->assertSame('/api/clarion-app/project-portfolio/settings/analysis-model', $sent['target'], 'the dot segments are removed before sending');
        $this->assertRefusedResult('show with id ../settings/analysis-model?', $result, $sent);
        foreach ([self::SAVED_MODEL, $this->serverId] as $secret) {
            $this->assertStringNotContainsString($secret, $result, 'no part of the setting reaches the assistant');
        }

        // scan now with id = "../settings/analysis-model/test?", with the
        // body a model test accepts (the model may pass any body)
        $result = $this->execute($conversation, 'projectPortfolio.projects.check', [
            'path' => ['id' => '../settings/analysis-model/test?'],
            'body' => ['server_id' => $this->serverId, 'model' => self::OTHER_MODEL],
        ]);
        $sent = $this->lastForwarded();
        $this->assertSame('POST', $sent['method']);
        $this->assertSame('/api/clarion-app/project-portfolio/settings/analysis-model/test?/check', $sent['target'], 'the dot segments are removed before sending');
        $this->assertRefusedResult('scan now with id ../settings/analysis-model/test?', $result, $sent);
        $this->assertSame(0, DB::table('project_portfolio_model_tests')->count(), 'no model test is started');
        $this->assertSame(0, DB::table('jobs')->count(), 'no job is queued');

        // scan now with id = "../projects/<uuid>/pause?"
        $result = $this->execute($conversation, 'projectPortfolio.projects.check', ['path' => ['id' => '../projects/'.$this->alphaId.'/pause?']]);
        $sent = $this->lastForwarded();
        $this->assertSame('/api/clarion-app/project-portfolio/projects/'.$this->alphaId.'/pause?/check', $sent['target'], 'the dot segments are removed before sending');
        $this->assertRefusedResult('scan now with id ../projects/<uuid>/pause?', $result, $sent);
        $this->assertFalse((bool) $this->projectColumn($this->alphaId, 'paused'), 'the project is not paused');

        $this->assertCount(3, $this->forwarded, 'three requests were sent');
        $this->assertSame($before, $this->snapshot(), 'nothing in the portfolio changes');
        $this->assertForwardedAsTheOwner($this->owner);
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    // --- (c) the four offered operations ---

    #[Test]
    public function the_four_offered_operations_answer_the_owner_with_only_the_owners_data(): void
    {
        $conversation = $this->buildWorld();

        $list = json_decode($this->execute($conversation, 'projectPortfolio.projects.index', []), true);
        $this->assertSame(200, $this->lastForwarded()['status'], 'list: '.$this->lastForwarded()['body']);
        $listed = array_column($list['data'] ?? [], 'id');
        sort($listed);
        $expected = [$this->alphaId, $this->betaId];
        sort($expected);
        $this->assertSame($expected, $listed, 'the list holds exactly the owner\'s projects');

        $shown = json_decode($this->execute($conversation, 'projectPortfolio.projects.show', ['path' => ['id' => $this->alphaId]]), true);
        $this->assertSame(200, $this->lastForwarded()['status'], 'show: '.$this->lastForwarded()['body']);
        $this->assertSame($this->alphaId, $shown['id'] ?? null, 'show returns the project asked for');
        $this->assertSame('git', $shown['kind'] ?? null, 'show returns the facts its check stored');
        $this->assertSame('main', $shown['git']['branch'] ?? null, 'show returns the branch its check stored');
        $this->assertSame($shown, $this->screenCall($this->owner, 'GET', '/api/clarion-app/project-portfolio/projects/'.$this->alphaId)->json(), 'show answers the assistant as it answers the screen');

        $notes = json_decode($this->execute($conversation, 'projectPortfolio.projects.changeNotes', ['path' => ['id' => $this->alphaId]]), true);
        $this->assertSame(200, $this->lastForwarded()['status'], 'change notes: '.$this->lastForwarded()['body']);
        $this->assertSame($this->alphaNotes, array_column($notes['data'] ?? [], 'id'), 'only this project\'s notes, newest first');

        $empty = json_decode($this->execute($conversation, 'projectPortfolio.projects.changeNotes', ['path' => ['id' => $this->betaId]]), true);
        $this->assertSame(200, $this->lastForwarded()['status']);
        $this->assertSame([], $empty['data'] ?? null, 'a project with no notes has an empty list');

        $before = $this->snapshotWithout('jobs', 'project_portfolio_locations');
        $checked = json_decode($this->execute($conversation, 'projectPortfolio.projects.check', ['path' => ['id' => $this->alphaId]]), true);
        $this->assertSame(202, $this->lastForwarded()['status'], 'scan now: '.$this->lastForwarded()['body']);
        $this->assertSame($this->alphaId, $checked['id'] ?? null, 'scan now answers with the project');
        $queued = DB::table('jobs')->pluck('payload')->all();
        $this->assertCount(1, $queued, 'scan now queues one check');
        $this->assertStringContainsString('CheckProjectJob', $queued[0], 'the queued job is the check');
        $this->assertStringContainsString($this->alphaId, $queued[0], 'the check is for the project asked for');
        $this->assertSame($before, $this->snapshotWithout('jobs', 'project_portfolio_locations'), 'scan now changes nothing but the check\'s schedule');

        $this->assertCount(5, $this->forwarded, 'five requests were sent');
        $this->assertForwardedAsTheOwner($this->owner);
    }

    #[Test]
    public function another_owners_project_is_not_found_through_execute_operation(): void
    {
        $conversation = $this->buildWorld();
        $before = $this->snapshot();

        foreach (['projectPortfolio.projects.show', 'projectPortfolio.projects.changeNotes', 'projectPortfolio.projects.check'] as $id) {
            $result = $this->execute($conversation, $id, ['path' => ['id' => $this->theirsId]]);
            $sent = $this->lastForwarded();

            $this->assertSame(404, $sent['status'], $id.' for another owner\'s project: '.$sent['body']);
            $this->assertSame(PortfolioOperations::NOT_FOUND, json_decode($sent['body'], true), $id.': the fixed not-found body');
            $this->assertSame('Error: '.$sent['body'], $result, $id.': the assistant is told exactly that');
        }

        $this->assertSame($before, $this->snapshot(), 'nothing in the portfolio changes');
        $this->assertForwardedAsTheOwner($this->owner);
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    #[Test]
    public function an_owner_with_no_projects_gets_an_empty_list(): void
    {
        $this->buildWorld();
        $nobody = $this->makeUser('Owner without projects');
        $conversation = $this->conversationFor($nobody);

        $list = json_decode($this->execute($conversation, 'projectPortfolio.projects.index', []), true);

        $this->assertSame(200, $this->lastForwarded()['status'], 'list: '.$this->lastForwarded()['body']);
        $this->assertSame([], $list['data'] ?? null, 'an empty list, not an error');
        $this->assertForwardedAsTheOwner($nobody);
    }

    // --- (d) the token ---

    #[Test]
    public function the_token_llm_client_mints_for_each_call_is_stored_named_mcp_tool_call(): void
    {
        $conversation = $this->buildWorld();

        $this->execute($conversation, 'projectPortfolio.projects.index', []);
        $this->execute($conversation, 'projectPortfolio.projects.update', $this->parametersFor(PortfolioOperations::row('projectPortfolio.projects.update')));

        $this->assertCount(2, $this->forwarded, 'two requests were sent');
        $this->assertCount(2, array_unique($this->mintedTokenIds), 'each call mints its own token');
        foreach ($this->forwarded as $sent) {
            $this->assertSame('McpToolCall', $sent['stored_name'], 'the minted token is stored named McpToolCall');
            $this->assertSame((string) $this->owner->id, $sent['stored_user_id'], 'the minted token belongs to the conversation\'s owner');
        }
        $this->assertSame(403, $this->forwarded[1]['status'], 'the rename is refused: '.$this->forwarded[1]['body']);
        $this->assertSame('alpha', $this->projectColumn($this->alphaId, 'name'), 'the project keeps its name');
        $this->assertForwardedAsTheOwner($this->owner);
        $this->assertPortfolioFailureBodiesAreSafe();
    }

    // --- the world ---

    /**
     * The owner with a checked git project (two change notes) and a checked
     * plain one (no notes), another owner with one project (one note), a
     * stand-in model server registered with two models and assigned to the
     * owner's roles, the owner's analysis model saved; nothing queued. Set
     * up through the screens: real Passport tokens with 80-character random
     * names, sent through the kernel. Returns the owner's conversation,
     * with the loopback installed.
     */
    private function buildWorld(): Conversation
    {
        $this->assertReady();
        $this->fixtures = new ProjectFixtures();
        $this->app['config']->set('project-portfolio.allowed_roots', $this->fixtures->root());

        $this->owner = $this->makeUser('Portfolio Owner');
        $this->otherOwner = $this->makeUser('Other Owner');

        $this->alphaDir = $this->fixtures->gitRepo('alpha');
        $this->betaDir = $this->fixtures->plainDir('beta');
        file_put_contents($this->betaDir.'/notes.txt', 'plain project');
        $this->theirsDir = $this->fixtures->plainDir('theirs');

        $this->alphaId = $this->addAndCheck($this->owner, $this->alphaDir);
        $this->betaId = $this->addAndCheck($this->owner, $this->betaDir);
        $this->theirsId = $this->addAndCheck($this->otherOwner, $this->theirsDir);

        $this->alphaNotes = [
            $this->seedNote($this->owner, $this->alphaId, 'Second change to alpha.', Carbon::now()->subHour()),
            $this->seedNote($this->owner, $this->alphaId, 'First change to alpha.', Carbon::now()->subHours(3)),
        ];
        $this->seedNote($this->otherOwner, $this->theirsId, 'A change to their project.', Carbon::now()->subHours(2));

        $this->standIn = ModelStandIn::start();
        $server = $this->standIn->register('Assistant execution stand-in', [self::SAVED_MODEL, self::OTHER_MODEL]);
        $this->serverId = (string) $server->id;
        $this->standIn->assignToEveryRole((string) $this->owner->id);
        $this->screenCall($this->owner, 'PUT', '/api/clarion-app/project-portfolio/settings/analysis-model', [
            'server_id' => $this->serverId,
            'model'     => self::SAVED_MODEL,
        ])->assertStatus(200);

        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing is queued before the calls under test');
        $this->assertSame('git', $this->projectColumn($this->alphaId, 'kind'), 'premise: the check found a git repository');
        $this->assertFalse((bool) $this->projectColumn($this->alphaId, 'paused'), 'premise: the project is active');
        $this->assertSame(
            self::SAVED_MODEL,
            $this->screenCall($this->owner, 'GET', '/api/clarion-app/project-portfolio/settings/analysis-model')->json('setting.model'),
            'premise: the screen reads the saved analysis model'
        );

        $this->loopBack();

        return $this->conversationFor($this->owner);
    }

    /** Add $dir as $owner through the screen and work its first check off the queue. */
    private function addAndCheck(User $owner, string $dir): string
    {
        $response = $this->screenCall($owner, 'POST', '/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201);
        $this->workTheQueue();

        return (string) $response->json('id');
    }

    /** Work the database queue until it is empty, one real worker run at a time. */
    private function workTheQueue(): void
    {
        for ($jobs = 0; DB::table('jobs')->count() > 0; $jobs++) {
            $this->assertLessThan(20, $jobs, 'the queue drains');
            $this->app->forgetScopedInstances();
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
        }
    }

    /**
     * One request as a screen: $user holding a real Passport personal
     * token with an 80-character random name, sent through the kernel
     * with the guards forgotten first.
     *
     * @param array<string, mixed> $body
     */
    private function screenCall(User $user, string $method, string $uri, array $body = []): TestResponse
    {
        $name = Str::random(80);
        $token = $user->createToken($name)->accessToken;
        $this->tokenSecrets[] = $name;
        $this->tokenSecrets[] = $token;
        $this->app['auth']->forgetGuards();

        try {
            return $this->call($method, $uri, [], [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_ACCEPT'        => 'application/json',
                'CONTENT_TYPE'       => 'application/json',
            ], $body === [] ? null : json_encode($body));
        } finally {
            $this->app['auth']->forgetGuards();
        }
    }

    /**
     * Hand every request llm-client sends to this application's kernel, as
     * curl would send it, and return the kernel's real response. What each
     * request carried and resolved is recorded in $forwarded.
     */
    private function loopBack(): void
    {
        Http::fake(function (ClientRequest $request) {
            $psr = $request->toPsrRequest();
            $uri = $psr->getUri();

            // curl without CURLOPT_PATH_AS_IS removes dot segments
            // (RFC 3986 5.2.4); Guzzle drops the fragment.
            $path = UriResolver::removeDotSegments($uri->getPath());
            $target = $path.($uri->getQuery() !== '' ? '?'.$uri->getQuery() : '');

            $authorization = $request->header('Authorization')[0] ?? '';
            $jwt = str_starts_with($authorization, 'Bearer ') ? substr($authorization, 7) : '';
            $tokenId = self::tokenIdOf($jwt);
            $this->mintedTokenIds[] = (string) $tokenId;
            $this->tokenSecrets[] = $jwt;
            $this->tokenSecrets[] = (string) $tokenId;
            $stored = $tokenId === null ? null : DB::table('oauth_access_tokens')->where('id', $tokenId)->first();

            $this->app['auth']->forgetGuards();
            $server = [
                'HTTP_AUTHORIZATION' => $authorization,
                'HTTP_ACCEPT'        => $request->header('Accept')[0] ?? 'application/json',
            ];
            $content = $request->body();
            if ($content !== '') {
                $server['CONTENT_TYPE'] = $request->header('Content-Type')[0] ?? 'application/json';
            }

            $response = $this->call($request->method(), $target, [], [], [], $server, $content === '' ? null : $content);

            $resolved = $this->app['auth']->guard('api')->user();
            $this->forwarded[] = [
                'url'               => $request->url(),
                'scheme_host'       => $uri->getScheme().'://'.$uri->getAuthority(),
                'method'            => $request->method(),
                'target'            => $target,
                'authorization'     => $authorization,
                'token_id'          => $tokenId,
                'stored_name'       => $stored?->name,
                'stored_user_id'    => $stored === null ? null : (string) $stored->user_id,
                'resolved_user_id'  => $resolved === null ? null : (string) $resolved->id,
                'resolved_token_id' => $resolved?->token()?->oauth_access_token_id,
                'status'            => $response->getStatusCode(),
                'body'              => (string) $response->getContent(),
                'response'          => $response,
            ];
            $this->app['auth']->forgetGuards();

            return Http::response(
                (string) $response->getContent(),
                $response->getStatusCode(),
                ['Content-Type' => (string) $response->headers->get('Content-Type')],
            );
        });
    }

    /** The token id (`jti`) of a Passport access token, without verifying it. */
    private static function tokenIdOf(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

        return is_array($claims) && is_string($claims['jti'] ?? null) ? $claims['jti'] : null;
    }

    /**
     * Every forwarded request went to the base URL, carried a freshly
     * minted token stored for $owner named McpToolCall, and the application
     * resolved $owner and that very token from it.
     */
    private function assertForwardedAsTheOwner(User $owner): void
    {
        $this->assertNotSame([], $this->forwarded, 'premise: requests were sent');
        $this->assertSame(count($this->forwarded), count(array_unique($this->mintedTokenIds)), 'each request carries a token minted for it');

        foreach ($this->forwarded as $i => $sent) {
            $what = "request {$i} ({$sent['method']} {$sent['target']})";
            $this->assertStringStartsWith(self::BASE_URL.'/api/', $sent['url'], $what.' goes to the application\'s base URL');
            $this->assertSame(self::BASE_URL, $sent['scheme_host'], $what.' goes to the application\'s host');
            $this->assertNotNull($sent['token_id'], $what.' carries a Passport token');
            $this->assertSame(PortfolioOperations::TOKEN_NAME, $sent['stored_name'], $what.': the token is stored named McpToolCall');
            $this->assertSame((string) $owner->id, $sent['stored_user_id'], $what.': the token belongs to the conversation\'s owner');
            $this->assertSame((string) $owner->id, $sent['resolved_user_id'], $what.': the application resolved the owner from the token');
            $this->assertSame($sent['token_id'], $sent['resolved_token_id'], $what.': the application resolved the token just minted');
        }
    }

    /** Every failure body the portfolio's routes sent meets the safety rules. */
    private function assertPortfolioFailureBodiesAreSafe(): void
    {
        $failures = array_values(array_filter($this->forwarded, static fn (array $sent): bool => $sent['status'] >= 400));
        $this->assertNotSame([], $failures, 'premise: the portfolio answered with a failure');

        $ids = [$this->alphaId, $this->betaId, $this->theirsId, (string) $this->owner->id, (string) $this->otherOwner->id, $this->serverId];
        foreach ($failures as $sent) {
            $this->assertSafeBody($sent['response'], "{$sent['method']} {$sent['target']}", [$this->alphaDir, $this->betaDir, $this->theirsDir, $this->fixtures->root()], $ids);
        }
    }

    /**
     * The route refused the request and the assistant was told exactly the
     * refusal body.
     *
     * @param array<string, mixed> $sent
     */
    private function assertRefusedResult(string $what, string $result, array $sent): void
    {
        $this->assertSame(403, $sent['status'], $what.' is refused by the route: '.$sent['body']);
        $this->assertSame(PortfolioOperations::REFUSAL, json_decode($sent['body'], true), $what.': the refusal body');
        $this->assertSame('Error: '.$sent['body'], $result, $what.': the assistant is told exactly the refusal');
    }

    /** @return array<string, mixed> */
    private function lastForwarded(): array
    {
        $this->assertNotSame([], $this->forwarded, 'a request was sent');

        return $this->forwarded[count($this->forwarded) - 1];
    }

    /** execute_operation, through llm-client's real meta-tool dispatch. */
    private function execute(Conversation $conversation, string $operationId, array $parameters): string
    {
        try {
            return $this->app->make(AgentLoopService::class)->executeMetaTool(
                'execute_operation',
                ['operationId' => $operationId, 'parameters' => $parameters],
                $conversation,
            );
        } finally {
            Context::flush();
        }
    }

    /**
     * Valid parameters for $row: what the screens send, against the owner's
     * git project.
     *
     * @param array{0: string, 1: string, 2: string, 3: bool} $row
     * @return array<string, mixed>
     */
    private function parametersFor(array $row): array
    {
        $body = PortfolioOperations::bodyFor($row, match ($row[0]) {
            'projectPortfolio.projects.store' => ['path' => $this->newDirectory('added-here')],
            'projectPortfolio.projects.move'  => ['path' => $this->newDirectory('moved-here')],
            'projectPortfolio.nodeSettings.addLocation' => ['path' => $this->newDirectory('allowed-here')],
            'projectPortfolio.nodeSettings.update'      => ['value' => 45],
            'projectPortfolio.settings.update',
            'projectPortfolio.settings.test'  => ['server_id' => $this->serverId, 'model' => self::OTHER_MODEL],
            default                           => [],
        });

        $parameters = [];
        if (str_contains($row[2], '{id}')) {
            $parameters['path'] = ['id' => $this->alphaId];
        }
        if (str_contains($row[2], '{setting}')) {
            $parameters['path'] = ['setting' => PortfolioOperations::SAMPLE_SETTING];
        }
        if (str_contains($row[2], '{key}')) {
            $parameters['path'] = ['key' => PortfolioOperations::SAMPLE_KEY];
        }
        if ($body !== []) {
            $parameters['body'] = $body;
        }

        return $parameters;
    }

    private function newDirectory(string $name): string
    {
        return $this->fixtures->plainDir($name.'-'.bin2hex(random_bytes(3)));
    }

    /**
     * The paused turn llm-client's synchronous loop stores when
     * execute_operation answers with $marker: one assistant message holding
     * the tool call, paused through llm-client's own PausedTurnWriter with
     * the pending confirmation the loop builds from the marker.
     *
     * @param array<string, mixed> $marker
     */
    private function pauseFor(Conversation $conversation, array $marker): Message
    {
        $callId = 'call_'.bin2hex(random_bytes(6));
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'content'         => '',
            'role'            => 'assistant',
            'user'            => $conversation->character,
            'responseTime'    => 0,
            'tool_data'       => ['tool_calls' => [[
                'id'       => $callId,
                'type'     => 'function',
                'function' => [
                    'name'      => 'execute_operation',
                    'arguments' => json_encode(['operationId' => $marker['operationId'], 'parameters' => $marker['parameters'] ?? []]),
                ],
            ]]],
        ]);

        app(PausedTurnWriter::class)->pause($message, PauseKind::Confirmation, [
            'tool_name'         => 'execute_operation',
            'confirmation_type' => $marker['confirmation_type'],
            'operationId'       => $marker['operationId'],
            'method'            => $marker['method'],
            'path'              => $marker['path'],
            'arguments'         => $marker['parameters'] ?? [],
            'expires_at'        => now()->addSeconds((int) config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
        ], new PausedTurnContext(pausedToolCallId: $callId, pendingToolResults: [], iteration: 1));

        return $message->fresh();
    }

    private function conversationFor(User $user): Conversation
    {
        return Conversation::create([
            'user_id'   => (string) $user->id,
            'title'     => 'Portfolio questions',
            'server_id' => $this->serverId,
            'model'     => self::SAVED_MODEL,
            'character' => 'assistant',
        ]);
    }

    private function seedNote(User $owner, string $projectId, string $text, Carbon $writtenAt): string
    {
        $id = (string) Str::uuid();
        DB::table('project_portfolio_change_notes')->insert([
            'id'           => $id,
            'user_id'      => (string) $owner->id,
            'project_id'   => $projectId,
            'text'         => $text,
            'written_at'   => $writtenAt,
            'period_start' => $writtenAt->copy()->subDay(),
            'period_end'   => $writtenAt,
            'model'        => self::SAVED_MODEL,
            'change_kind'  => 'commits',
            'created_at'   => $writtenAt,
            'updated_at'   => $writtenAt,
        ]);

        return $id;
    }

    private function projectColumn(string $id, string $column): mixed
    {
        $row = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $this->assertNotNull($row, "the project {$id} exists");

        return $row->{$column};
    }

    /**
     * Every row of every portfolio table and of the queue, in a fixed order.
     *
     * @return array<string, list<string>>
     */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (array_merge(self::PORTFOLIO_TABLES, ['jobs']) as $table) {
            $rows = DB::table($table)->get()->map(static fn ($row) => json_encode((array) $row))->all();
            sort($rows);
            $snapshot[$table] = $rows;
        }

        return $snapshot;
    }

    /**
     * This node settings table as stored, every column read as hex on the
     * server, so a change of any byte shows.
     *
     * @return list<array<string, ?string>>
     */
    private function nodeSettingsBytes(): array
    {
        $columns = ['node_id', 'allowed_locations', 'pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day', 'changed_at', 'created_at', 'updated_at'];
        $select = implode(', ', array_map(static fn (string $c): string => "HEX(`$c`) AS `$c`", $columns));

        return array_map(
            static fn ($row): array => (array) $row,
            DB::select("SELECT $select FROM project_portfolio_node_settings ORDER BY node_id")
        );
    }

    /** @return array<string, list<string>> */
    private function snapshotWithout(string ...$tables): array
    {
        return array_diff_key($this->snapshot(), array_flip($tables));
    }

    private function makeUser(string $name): User
    {
        $id = (string) Str::uuid();

        return User::forceCreate([
            'id'       => $id,
            'name'     => $name,
            'email'    => 'assistant-'.$id.'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }

    /** The queue and users tables, on the throwaway database only. */
    private function ensureTables(): void
    {
        if (!Schema::hasTable('jobs')) {
            DB::statement('CREATE TABLE jobs (
                id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                queue varchar(255) NOT NULL,
                payload longtext NOT NULL,
                attempts tinyint unsigned NOT NULL,
                reserved_at int unsigned NULL,
                available_at int unsigned NOT NULL,
                created_at int unsigned NOT NULL
            )');
        }
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }
}
