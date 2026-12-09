<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The node's analysis model setting over HTTP: what Settings shows (the
 * servers and models llm-client knows, the current choice, the limits, the
 * setup sentence), saving with the refusals in their fixed order, clearing,
 * any signed-in user seeing and changing the node's one choice, each node
 * keeping its own, and a renamed, deleted or unlisted choice. No response
 * carries a server's address or token.
 */
class AnalysisSettingsTest extends TestCase
{
    private const URL = 'http://settings-host.invalid:7777/v1';

    private const TOKEN = 'sk-settings-SECRET-5151';

    private const NO_SERVERS = 'No model server is registered with the assistant on this node. Registering one, for example a hosted OpenAI-compatible server, is a setup step done on the node in the assistant\'s model server settings. Then refresh its model list and come back here.';

    private const UNAVAILABLE = 'The assistant is not installed on this node, so no analysis model can be chosen here.';

    private const REFUSALS = [
        'assistant_unavailable' => 'The assistant is not installed on this node, so no analysis model can be chosen here.',
        'invalid'               => 'Choose a model server and a model.',
        'unknown_server'        => 'That model server is not known to the assistant on this node.',
        'model_too_long'        => 'The model name must be at most 255 characters.',
        'model_not_listed'      => 'That model is not listed on the chosen server. Refresh the server\'s model list in the assistant\'s settings.',
    ];

    private const BODY_KEYS = ['available', 'setting', 'servers', 'limits', 'setup_sentence'];

    private const SETTING_KEYS = ['server_id', 'server_name', 'model', 'changed_at', 'server_exists', 'model_listed'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- GET ---

    #[Test]
    public function with_no_server_registered_settings_shows_the_setup_sentence_and_no_choice(): void
    {
        $body = $this->show($this->makeUser());

        $this->assertEqualsCanonicalizing(self::BODY_KEYS, array_keys($body));
        $this->assertTrue($body['available'], 'the assistant is installed');
        $this->assertNull($body['setting'], 'nothing chosen');
        $this->assertSame([], $body['servers'], 'no server to choose');
        $this->assertSame(self::NO_SERVERS, $body['setup_sentence']);
    }

    #[Test]
    public function without_the_assistant_settings_says_so(): void
    {
        $this->server('S', ['M1']);
        $this->unbindOneShot();

        $body = $this->show($this->makeUser());

        $this->assertFalse($body['available']);
        $this->assertSame(self::UNAVAILABLE, $body['setup_sentence']);
    }

    #[Test]
    public function the_servers_are_listed_by_name_with_their_models_and_nothing_else(): void
    {
        $zeta = $this->server('Zeta', ['z-2', 'z-1']);
        $alpha = $this->server('Alpha', ['a-1']);
        $gone = $this->server('Gone', ['g-1']);
        $gone->delete();

        $body = $this->show($this->makeUser());

        $this->assertNull($body['setup_sentence'], 'servers exist, so no setup sentence');
        $this->assertSame(
            [
                ['id' => (string) $alpha->id, 'name' => 'Alpha', 'models' => ['a-1']],
                ['id' => (string) $zeta->id, 'name' => 'Zeta', 'models' => ['z-1', 'z-2']],
            ],
            $body['servers'],
            'live servers by name, their models sorted, the deleted one absent'
        );
        foreach ($body['servers'] as $server) {
            $this->assertSame(['id', 'name', 'models'], array_keys($server), 'id, name and model names only');
        }
    }

    #[Test]
    public function the_limits_are_the_nodes_configuration(): void
    {
        $user = $this->makeUser();

        $this->assertSame(['per_run' => 20, 'per_day' => 200], $this->show($user)['limits'], 'the defaults');

        config([
            'project-portfolio.describe_per_run_limit' => 5,
            'project-portfolio.describe_daily_limit'   => 50,
        ]);

        $this->assertSame(['per_run' => 5, 'per_day' => 50], $this->show($user)['limits']);
    }

    // --- PUT ---

    #[Test]
    public function saving_a_server_and_model_shows_them_with_the_time_of_the_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00:00', 'UTC'));
        $server = $this->server('S', ['M1', 'M2']);
        $user = $this->makeUser();

        $response = $this->actingAs($user)->putJson($this->api('/settings/analysis-model'), [
            'server_id' => (string) $server->id,
            'model'     => 'M2',
        ]);

        $response->assertStatus(200);
        $body = $response->json();
        $this->assertEqualsCanonicalizing(self::BODY_KEYS, array_keys($body), 'the same body as GET');
        $this->assertSetting($body, (string) $server->id, 'S', 'M2', true, true);
        $this->assertTrue(Carbon::parse($body['setting']['changed_at'])->equalTo(Carbon::now()), 'changed_at is the time of the save');

        $this->assertSame($body, $this->show($user), 'GET shows the saved choice');

        $row = DB::table('project_portfolio_settings')->where('node_id', self::NODE_A)->first();
        $this->assertNotNull($row, 'the choice is stored for this node');
        $this->assertSame([(string) $server->id, 'M2'], [(string) $row->server_id, $row->model]);
    }

    #[Test]
    public function the_model_name_is_trimmed_before_it_is_checked_and_stored(): void
    {
        $server = $this->server('S', ['M2']);

        $body = $this->save($this->makeUser(), (string) $server->id, "  M2 \t")->assertStatus(200)->json();

        $this->assertSame('M2', $body['setting']['model']);
        $this->assertSame('M2', DB::table('project_portfolio_settings')->where('node_id', self::NODE_A)->value('model'));
    }

    #[Test]
    public function a_listed_model_of_255_multibyte_characters_is_accepted(): void
    {
        $model = str_repeat('é', 255);
        $server = $this->server('S', [$model]);

        $body = $this->save($this->makeUser(), (string) $server->id, $model)->assertStatus(200)->json();

        $this->assertSame($model, $body['setting']['model']);
    }

    /** @return array<string, array{0: array<string, mixed>|null}> */
    public static function invalidBodies(): array
    {
        return [
            'nothing'                    => [[]],
            'no model'                   => [['server_id' => '{server}']],
            'no server'                  => [['model' => 'M2']],
            'server id not a uuid'       => [['server_id' => 'not-a-uuid', 'model' => 'M2']],
            'server id empty'            => [['server_id' => '', 'model' => 'M2']],
            'model empty'                => [['server_id' => '{server}', 'model' => '']],
            'model empty after trimming' => [['server_id' => '{server}', 'model' => " \t "]],
            'model with a control char'  => [['server_id' => '{server}', 'model' => "M\x072"]],
            'model with a newline'       => [['server_id' => '{server}', 'model' => "M\n2"]],
            'model not a string'         => [['server_id' => '{server}', 'model' => ['M2']]],
        ];
    }

    #[DataProvider('invalidBodies')]
    #[Test]
    public function an_invalid_choice_is_refused(array $body): void
    {
        $server = $this->server('S', ['M2', "M\x072", "M\n2"]);
        $user = $this->makeUser();
        $body = array_map(fn ($v) => $v === '{server}' ? (string) $server->id : $v, $body);

        $response = $this->actingAs($user)->putJson($this->api('/settings/analysis-model'), $body);

        $this->assertRefusal($response, 'invalid', $server, $user);
        $this->assertNothingSaved();
    }

    #[Test]
    public function an_unknown_or_deleted_server_is_refused(): void
    {
        $user = $this->makeUser();
        $trashed = $this->server('Trashed', ['M2']);
        $trashed->delete();

        $this->assertRefusal($this->save($user, (string) Str::uuid(), 'M2'), 'unknown_server', $trashed, $user);
        $this->assertRefusal($this->save($user, (string) $trashed->id, 'M2'), 'unknown_server', $trashed, $user);
        $this->assertNothingSaved();
    }

    #[Test]
    public function a_model_name_of_256_characters_is_refused_even_when_listed(): void
    {
        $long = str_repeat('m', 256);
        $server = $this->server('S', [$long]);
        $user = $this->makeUser();

        $this->assertRefusal($this->save($user, (string) $server->id, $long), 'model_too_long', $server, $user);
        $this->assertRefusal($this->save($user, (string) $server->id, str_repeat('é', 256)), 'model_too_long', $server, $user);
        $this->assertNothingSaved();
    }

    #[Test]
    public function a_model_the_server_does_not_list_is_refused(): void
    {
        $server = $this->server('S', ['M1']);
        $other = $this->server('Other', ['M2']);
        $user = $this->makeUser();

        $this->assertRefusal($this->save($user, (string) $server->id, 'M2'), 'model_not_listed', $server, $user);
        $this->assertRefusal($this->save($user, (string) $other->id, 'M1'), 'model_not_listed', $other, $user);
        $this->assertNothingSaved();
    }

    #[Test]
    public function the_refusals_are_decided_in_their_fixed_order(): void
    {
        $long = str_repeat('m', 256);
        $server = $this->server('S', ['M1']);
        $user = $this->makeUser();

        // unknown_server before model_too_long and model_not_listed.
        $this->assertRefusal($this->save($user, (string) Str::uuid(), $long), 'unknown_server', $server, $user);
        // model_too_long before model_not_listed.
        $this->assertRefusal($this->save($user, (string) $server->id, $long), 'model_too_long', $server, $user);
        // invalid before unknown_server.
        $this->assertRefusal($this->save($user, 'not-a-uuid', $long), 'invalid', $server, $user);

        // assistant_unavailable before everything else.
        $this->unbindOneShot();
        $this->assertRefusal($this->save($user, 'not-a-uuid', ''), 'assistant_unavailable', $server, $user);
        $this->assertRefusal($this->save($user, (string) $server->id, 'M1'), 'assistant_unavailable', $server, $user);

        $this->assertNothingSaved();
    }

    // --- DELETE ---

    #[Test]
    public function clearing_leaves_no_choice_and_stamps_the_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00:00', 'UTC'));
        $server = $this->server('S', ['M2']);
        $user = $this->makeUser();
        $this->save($user, (string) $server->id, 'M2')->assertStatus(200);

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:30:00', 'UTC'));
        $response = $this->actingAs($user)->deleteJson($this->api('/settings/analysis-model'));

        $response->assertStatus(200);
        $body = $response->json();
        $this->assertEqualsCanonicalizing(self::BODY_KEYS, array_keys($body), 'the same body as GET');
        $this->assertNull($body['setting'], 'no choice');
        $this->assertNotEmpty($body['servers'], 'the servers are still offered');
        $this->assertNull($this->show($user)['setting']);

        $row = DB::table('project_portfolio_settings')->where('node_id', self::NODE_A)->first();
        $this->assertNotNull($row, 'the node keeps its row');
        $this->assertNull($row->server_id);
        $this->assertNull($row->model);
        $this->assertTrue(Carbon::parse($row->changed_at)->equalTo(Carbon::now()), 'changed_at is the time of the clear');
    }

    // --- one choice per node ---

    #[Test]
    public function every_signed_in_user_sees_and_changes_the_nodes_one_choice(): void
    {
        $server = $this->server('S', ['M1', 'M2']);
        $a = $this->makeUser();
        $b = $this->makeUser();

        $this->save($a, (string) $server->id, 'M1')->assertStatus(200);
        $this->assertSame('M1', $this->show($b)['setting']['model'] ?? null, 'B sees the choice A made');

        $this->save($b, (string) $server->id, 'M2')->assertStatus(200);
        $this->assertSame('M2', $this->show($a)['setting']['model'] ?? null, 'A sees the choice B made');

        $this->actingAs($b)->deleteJson($this->api('/settings/analysis-model'))->assertStatus(200);
        $this->assertNull($this->show($a)['setting'], 'B cleared the choice for A too');

        $this->assertSame(1, DB::table('project_portfolio_settings')->count(), 'one row for the node, not one per user');
    }

    #[Test]
    public function each_node_keeps_its_own_choice(): void
    {
        $first = $this->server('First', ['M1']);
        $second = $this->server('Second', ['M2']);
        $user = $this->makeUser();

        $this->save($user, (string) $first->id, 'M1')->assertStatus(200);

        $this->asNode(self::NODE_B);
        $this->assertNull($this->show($user)['setting'], "node B has no choice of its own yet");
        $this->save($user, (string) $second->id, 'M2')->assertStatus(200);

        $this->asNode(self::NODE_A);
        $this->assertSetting($this->show($user), (string) $first->id, 'First', 'M1', true, true);

        $this->asNode(self::NODE_B);
        $this->assertSetting($this->show($user), (string) $second->id, 'Second', 'M2', true, true);

        $this->assertSame(
            [self::NODE_A => (string) $first->id, self::NODE_B => (string) $second->id],
            DB::table('project_portfolio_settings')->orderBy('node_id')->pluck('server_id', 'node_id')->map(fn ($v) => (string) $v)->all(),
            'one row per node'
        );
    }

    // --- a choice whose server or model changed ---

    #[Test]
    public function a_renamed_server_is_shown_under_its_new_name_and_stays_chosen(): void
    {
        $server = $this->server('Old name', ['M2']);
        $user = $this->makeUser();
        $this->save($user, (string) $server->id, 'M2')->assertStatus(200);

        $server->name = 'New name';
        $server->save();

        $this->assertSetting($this->show($user), (string) $server->id, 'New name', 'M2', true, true);
    }

    #[Test]
    public function a_deleted_server_is_shown_as_gone_with_the_choice_kept(): void
    {
        $server = $this->server('S', ['M2']);
        $user = $this->makeUser();
        $this->save($user, (string) $server->id, 'M2')->assertStatus(200);

        $server->delete();

        $body = $this->show($user);
        $this->assertSetting($body, (string) $server->id, null, 'M2', false, false);
        $this->assertSame([], $body['servers'], 'the deleted server is not offered');
    }

    #[Test]
    public function a_model_no_longer_listed_is_shown_as_unlisted_with_the_choice_kept(): void
    {
        $server = $this->server('S', ['M1', 'M2']);
        $user = $this->makeUser();
        $this->save($user, (string) $server->id, 'M2')->assertStatus(200);

        LanguageModel::where('server_id', $server->id)->where('name', 'M2')->firstOrFail()->delete();

        $this->assertSetting($this->show($user), (string) $server->id, 'S', 'M2', true, false);
    }

    // --- secrets ---

    #[Test]
    public function no_response_contains_a_server_address_or_token(): void
    {
        $server = $this->server('S', ['M2']);
        $user = $this->makeUser();

        $responses = [
            $this->actingAs($user)->getJson($this->api('/settings/analysis-model')),
            $this->save($user, (string) $server->id, 'M2'),
            $this->save($user, (string) $server->id, 'M9'),
            $this->actingAs($user)->getJson($this->api('/settings/analysis-model')),
            $this->actingAs($user)->deleteJson($this->api('/settings/analysis-model')),
        ];

        $this->assertSame([200, 200, 422, 200, 200], array_map(fn (TestResponse $r) => $r->status(), $responses), 'premise: each request was answered');
        foreach ($responses as $response) {
            $content = (string) $response->getContent();
            $this->assertStringNotContainsString('settings-host', $content, 'no server address');
            $this->assertStringNotContainsString(self::TOKEN, $content, 'no token');
            $this->assertStringNotContainsString('server_url', $content);
            $this->assertStringNotContainsString('"token"', $content);
        }
    }

    // --- helpers ---

    /** @return array<string, mixed> the GET body (200) */
    private function show(User $user): array
    {
        $response = $this->actingAs($user)->getJson($this->api('/settings/analysis-model'));
        $response->assertStatus(200);

        return $response->json();
    }

    private function save(User $user, string $serverId, string $model): TestResponse
    {
        return $this->actingAs($user)->putJson($this->api('/settings/analysis-model'), [
            'server_id' => $serverId,
            'model'     => $model,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function assertSetting(array $body, string $serverId, ?string $serverName, string $model, bool $serverExists, bool $modelListed): void
    {
        $this->assertIsArray($body['setting'], 'a choice is shown');
        $this->assertEqualsCanonicalizing(self::SETTING_KEYS, array_keys($body['setting']));
        $this->assertSame($serverId, $body['setting']['server_id']);
        $this->assertSame($serverName, $body['setting']['server_name']);
        $this->assertSame($model, $body['setting']['model']);
        $this->assertSame($serverExists, $body['setting']['server_exists'], 'server_exists');
        $this->assertSame($modelListed, $body['setting']['model_listed'], 'model_listed');
        $this->assertNotNull($body['setting']['changed_at'], 'changed_at');
    }

    private function assertRefusal(TestResponse $response, string $reason, Server $server, User $user): void
    {
        $response->assertStatus(422);
        $body = $response->json();
        $this->assertSame(['reason' => $reason, 'message' => self::REFUSALS[$reason]], $body, "the {$reason} refusal, exactly");

        $message = (string) $body['message'];
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        foreach ([(string) $server->id, (string) $user->id, self::NODE_A, 'settings-host', self::TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), 'no id or address in a refusal');
        }
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(
            0,
            DB::table('project_portfolio_settings')->whereNotNull('server_id')->count(),
            'a refused choice is not stored'
        );
    }

    /** @param list<string> $models */
    private function server(string $name, array $models = []): Server
    {
        $server = Server::create([
            'name'          => $name,
            'server_url'    => self::URL,
            'token'         => self::TOKEN,
            'provider_type' => ProviderType::OpenAI->value,
        ]);
        foreach ($models as $model) {
            LanguageModel::create(['name' => $model, 'server_id' => $server->id]);
        }

        return $server;
    }

    /** Remove llm-client's one-shot binding, as on a host without its provider. */
    private function unbindOneShot(): void
    {
        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertFalse($this->app->bound(OneShotModelRequests::class), 'premise: the binding is gone');
    }
}
