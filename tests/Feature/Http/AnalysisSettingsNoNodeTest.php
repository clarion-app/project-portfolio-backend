<?php

namespace Tests\Feature\Http;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The setting belongs to a node, so on a node with no node id nothing can
 * be chosen, cleared or tested: GET says why, and each change is refused
 * with one fixed sentence that names no id. Nothing is stored or queued.
 */
class AnalysisSettingsNoNodeTest extends TestCase
{
    private const NO_NODE = [
        'reason'  => 'node_not_configured',
        'message' => 'This node has no node id yet, so no analysis model can be chosen here. The node owner must finish the node\'s setup.',
    ];

    #[Test]
    public function without_a_node_id_nothing_can_be_chosen_cleared_or_tested(): void
    {
        $server = Server::create([
            'name'          => 'S',
            'server_url'    => 'http://no-node.invalid:7777/v1',
            'token'         => 'sk-no-node-SECRET',
            'provider_type' => ProviderType::OpenAI->value,
        ]);
        LanguageModel::create(['name' => 'M1', 'server_id' => $server->id]);
        $user = $this->makeUser();
        $this->asNode('');

        $show = $this->actingAs($user)->getJson($this->api('/settings/analysis-model'))->assertStatus(200)->json();
        $this->assertTrue($show['available']);
        $this->assertNull($show['setting']);
        $this->assertSame(self::NO_NODE['message'], $show['setup_sentence']);

        $choice = ['server_id' => (string) $server->id, 'model' => 'M1'];
        $responses = [
            $this->actingAs($user)->putJson($this->api('/settings/analysis-model'), $choice),
            $this->actingAs($user)->deleteJson($this->api('/settings/analysis-model')),
            $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), $choice),
        ];
        foreach ($responses as $response) {
            $response->assertStatus(422);
            $this->assertSame(self::NO_NODE, $response->json());
            $this->assertLessThanOrEqual(255, mb_strlen(self::NO_NODE['message']));
        }

        $result = $this->actingAs($user)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200);
        $this->assertSame('null', trim((string) $result->getContent()), 'no test on a node with no id');

        $this->assertSame(0, DB::table('project_portfolio_settings')->count(), 'nothing stored');
        $this->assertSame(0, DB::table('project_portfolio_model_tests')->count(), 'no test row');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }
}
