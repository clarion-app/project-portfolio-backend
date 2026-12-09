<?php

namespace Tests\Feature\Analysis;

use Carbon\Carbon;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModel;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModelState;
use ClarionApp\ProjectPortfolio\Analysis\ModelCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The model servers and models a node can choose from, read from
 * llm-client's own rows (never their address or token), and the state of
 * the node's chosen analysis model as every reader sees it.
 */
class ModelCatalogTest extends TestCase
{
    private const URL = 'http://catalog-host.invalid:7777/v1';

    private const TOKEN = 'sk-catalog-SECRET-9191';

    // --- ModelCatalog ---

    #[Test]
    public function the_servers_are_the_live_ones_by_name_with_id_and_name_only(): void
    {
        $zeta = $this->server('Zeta');
        $alpha = $this->server('Alpha');
        $gone = $this->server('Gone');
        $gone->delete();
        $this->assertSoftDeleted($gone);

        $servers = $this->catalog()->servers();

        $this->assertSame(
            [
                ['id' => (string) $alpha->id, 'name' => 'Alpha'],
                ['id' => (string) $zeta->id, 'name' => 'Zeta'],
            ],
            array_map(fn ($s) => ['id' => (string) $s['id'], 'name' => $s['name']], $servers),
            'live servers, sorted by name; the trashed one is absent'
        );
        foreach ($servers as $server) {
            $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($server), 'each server has its id and name only');
        }
    }

    #[Test]
    public function the_models_are_the_live_names_of_that_server_sorted(): void
    {
        $server = $this->server('S', ['model-b', 'model-a', 'model-c']);
        $other = $this->server('Other', ['other-model']);
        LanguageModel::where('server_id', $server->id)->where('name', 'model-c')->firstOrFail()->delete();

        $this->assertSame(['model-a', 'model-b'], $this->catalog()->models((string) $server->id), 'sorted, trashed model absent, other servers excluded');
        $this->assertSame(['other-model'], $this->catalog()->models((string) $other->id));
        $this->assertSame([], $this->catalog()->models((string) Str::uuid()), 'an unknown server has no models');
    }

    #[Test]
    public function the_server_name_is_null_for_a_trashed_or_absent_server(): void
    {
        $live = $this->server('Live');
        $trashed = $this->server('Trashed');

        $this->assertSame('Live', $this->catalog()->serverName((string) $live->id), 'a live server has its name');
        $this->assertSame('Trashed', $this->catalog()->serverName((string) $trashed->id), 'premise: the name before deletion');

        $trashed->delete();

        $this->assertNull($this->catalog()->serverName((string) $trashed->id), 'trashed');
        $this->assertNull($this->catalog()->serverName((string) Str::uuid()), 'absent');
        $this->assertNull($this->catalog()->serverName(null), 'no id');
    }

    #[Test]
    public function a_model_is_listed_only_on_its_own_live_server(): void
    {
        $server = $this->server('S', ['portfolio-model']);
        $other = $this->server('Other', ['other-model']);

        $this->assertTrue($this->catalog()->isListed((string) $server->id, 'portfolio-model'), 'listed');
        $this->assertFalse($this->catalog()->isListed((string) $server->id, 'other-model'), "another server's model");
        $this->assertFalse($this->catalog()->isListed((string) $server->id, 'never-heard-of'), 'not listed');
        $this->assertTrue($this->catalog()->isListed((string) $other->id, 'other-model'), 'listed on its own server');

        $server->delete();
        $this->assertFalse($this->catalog()->isListed((string) $server->id, 'portfolio-model'), 'a trashed server lists nothing');
    }

    #[Test]
    public function the_catalog_is_available_only_while_the_one_shot_service_is_bound(): void
    {
        $this->assertTrue($this->app->bound(OneShotModelRequests::class), "premise: llm-client binds its one-shot service");
        $this->assertTrue($this->catalog()->available(), 'available with the binding');

        $this->unbindOneShot();

        $this->assertFalse($this->catalog()->available(), 'unavailable without the binding');
    }

    #[Test]
    public function nothing_the_catalog_returns_contains_a_server_address_or_token(): void
    {
        $server = $this->server('S', ['portfolio-model']);
        $catalog = $this->catalog();

        $everything = json_encode([
            $catalog->servers(),
            $catalog->models((string) $server->id),
            $catalog->serverName((string) $server->id),
        ]);

        $this->assertStringContainsString('portfolio-model', (string) $everything, 'premise: the catalog returned the server and its model');
        $this->assertStringNotContainsString('catalog-host', (string) $everything, 'no server address');
        $this->assertStringNotContainsString(self::TOKEN, (string) $everything, 'no token');
    }

    // --- AnalysisModel::current() ---

    #[Test]
    public function with_no_setting_the_state_is_unset(): void
    {
        $this->server('S', ['portfolio-model']);

        $this->assertSame(AnalysisModelState::UNSET, $this->current(self::NODE_A)->kind, 'no row');

        $this->setting(self::NODE_A, null, null);
        $this->assertSame(AnalysisModelState::UNSET, $this->current(self::NODE_A)->kind, 'a cleared row');
    }

    #[Test]
    public function a_saved_choice_is_ready_with_the_server_name_and_model(): void
    {
        $server = $this->server('S', ['portfolio-model']);
        $this->setting(self::NODE_A, (string) $server->id, 'portfolio-model');

        $state = $this->current(self::NODE_A);

        $this->assertSame(AnalysisModelState::READY, $state->kind);
        $this->assertTrue($state->isReady());
        $this->assertSame((string) $server->id, $state->serverId);
        $this->assertSame('S', $state->serverName);
        $this->assertSame('portfolio-model', $state->model);
        $this->assertTrue($state->modelListed, 'the model is on the server');
    }

    #[Test]
    public function a_trashed_server_is_gone_and_keeps_the_choice(): void
    {
        $server = $this->server('S', ['portfolio-model']);
        $this->setting(self::NODE_A, (string) $server->id, 'portfolio-model');
        $this->assertSame(AnalysisModelState::READY, $this->current(self::NODE_A)->kind, 'premise: ready before the deletion');

        $server->delete();

        $state = $this->current(self::NODE_A);
        $this->assertSame(AnalysisModelState::SERVER_GONE, $state->kind);
        $this->assertFalse($state->isReady());
        $this->assertSame((string) $server->id, $state->serverId);
        $this->assertSame('portfolio-model', $state->model);
    }

    #[Test]
    public function a_server_id_with_no_row_is_gone(): void
    {
        $this->server('S', ['portfolio-model']);
        $absent = (string) Str::uuid();
        $this->setting(self::NODE_A, $absent, 'portfolio-model');

        $state = $this->current(self::NODE_A);
        $this->assertSame(AnalysisModelState::SERVER_GONE, $state->kind);
        $this->assertSame($absent, $state->serverId);
    }

    #[Test]
    public function a_renamed_server_is_still_the_choice_under_its_new_name(): void
    {
        $server = $this->server('Old name', ['portfolio-model']);
        $this->setting(self::NODE_A, (string) $server->id, 'portfolio-model');

        $server->name = 'New name';
        $server->save();

        $state = $this->current(self::NODE_A);
        $this->assertSame(AnalysisModelState::READY, $state->kind);
        $this->assertSame((string) $server->id, $state->serverId, 'the same server');
        $this->assertSame('New name', $state->serverName);
    }

    #[Test]
    public function a_model_no_longer_listed_is_still_ready_but_marked_unlisted(): void
    {
        $server = $this->server('S', ['portfolio-model', 'another-model']);
        $this->setting(self::NODE_A, (string) $server->id, 'portfolio-model');
        $this->assertTrue($this->current(self::NODE_A)->modelListed, 'premise: listed before the deletion');

        LanguageModel::where('server_id', $server->id)->where('name', 'portfolio-model')->firstOrFail()->delete();

        $state = $this->current(self::NODE_A);
        $this->assertSame(AnalysisModelState::READY, $state->kind, 'the choice stands');
        $this->assertSame('portfolio-model', $state->model);
        $this->assertFalse($state->modelListed, 'the model is no longer on the server');
    }

    #[Test]
    public function without_the_one_shot_service_the_state_is_unavailable(): void
    {
        $server = $this->server('S', ['portfolio-model']);
        $this->setting(self::NODE_A, (string) $server->id, 'portfolio-model');
        $this->assertSame(AnalysisModelState::READY, $this->current(self::NODE_A)->kind, 'premise: ready with the binding');

        $this->unbindOneShot();

        $this->assertSame(AnalysisModelState::UNAVAILABLE, $this->current(self::NODE_A)->kind);
    }

    #[Test]
    public function each_node_reads_its_own_setting(): void
    {
        $first = $this->server('First', ['model-1']);
        $second = $this->server('Second', ['model-2']);
        $this->setting(self::NODE_A, (string) $first->id, 'model-1');
        $this->setting(self::NODE_B, (string) $second->id, 'model-2');

        $a = $this->current(self::NODE_A);
        $b = $this->current(self::NODE_B);
        $this->assertSame([(string) $first->id, 'model-1'], [$a->serverId, $a->model], 'node A');
        $this->assertSame([(string) $second->id, 'model-2'], [$b->serverId, $b->model], 'node B');

        $this->assertSame(
            AnalysisModelState::UNSET,
            $this->current('33333333-3333-4333-8333-333333333333')->kind,
            'a node with no row has no choice, whatever other nodes chose'
        );
    }

    // --- helpers ---

    private function catalog(): ModelCatalog
    {
        return $this->app->make(ModelCatalog::class);
    }

    private function current(string $nodeId): AnalysisModelState
    {
        return $this->app->make(AnalysisModel::class)->current($nodeId);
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

    private function setting(string $nodeId, ?string $serverId, ?string $model): void
    {
        DB::table('project_portfolio_settings')->updateOrInsert(
            ['node_id' => $nodeId],
            ['server_id' => $serverId, 'model' => $model, 'changed_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()],
        );
    }

    /** Remove llm-client's one-shot binding, as on a host without its provider. */
    private function unbindOneShot(): void
    {
        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertFalse($this->app->bound(OneShotModelRequests::class), 'premise: the binding is gone');
    }
}
