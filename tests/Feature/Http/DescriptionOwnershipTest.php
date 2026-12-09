<?php

namespace Tests\Feature\Http;

use ClarionApp\LlmClient\Contracts\ProviderType;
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
 * The analysis model settings and test routes need a signed-in user: with
 * none, each answers 401 and changes nothing. A description is shown only
 * to its project's owner: another user's described project is 404 on show,
 * absent from the list, and its text is in no response.
 */
class DescriptionOwnershipTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private const DESCRIPTION = 'The owner-only description of the finch tool.';

    protected function tearDown(): void
    {
        $this->stopStandIns();
        parent::tearDown();
    }

    #[Test]
    public function another_users_description_is_in_no_response(): void
    {
        $fixtures = new ProjectFixtures();
        try {
            $this->allowRoots($fixtures->root());
            $dir = $fixtures->plainDir('finch');
            file_put_contents($dir.'/README.md', "The finch tool.\n");
            $owner = $this->makeUser();
            $other = $this->makeUser();
            $id = $this->addAndCheck($dir, $owner);
            $this->chosenStandIn([ModelStandIn::ok(self::DESCRIPTION)]);
            $this->assertSame('queued', $this->describeAndWork());
            $this->assertSame(self::DESCRIPTION, $this->shownProject($id, $owner)['description']['text'] ?? null, 'premise: the owner sees the description');

            $show = $this->actingAs($other)->getJson($this->api('/projects/'.$id));
            $show->assertStatus(404);
            $list = $this->actingAs($other)->getJson($this->api('/projects'));
            $list->assertStatus(200);
            $this->assertSame([], array_column($list->json('data'), 'id'), 'absent from the other user\'s list');

            foreach ([$show, $list] as $response) {
                $this->assertStringNotContainsString(self::DESCRIPTION, (string) $response->getContent());
            }
        } finally {
            $fixtures->cleanup();
        }
    }

    /** @return array<string, array{0: string}> */
    public static function settingsRoutes(): array
    {
        return [
            'show settings' => ['show'],
            'save settings' => ['update'],
            'clear settings' => ['clear'],
            'request a test' => ['test'],
            'show the test result' => ['testResult'],
        ];
    }

    #[DataProvider('settingsRoutes')]
    #[Test]
    public function each_settings_route_needs_a_signed_in_user_and_changes_nothing(string $route): void
    {
        $server = Server::create([
            'name'          => 'S',
            'server_url'    => 'http://ownership-host.invalid:7777/v1',
            'token'         => 'sk-ownership-SECRET',
            'provider_type' => ProviderType::OpenAI->value,
        ]);
        LanguageModel::create(['name' => 'M2', 'server_id' => $server->id]);
        $choice = ['server_id' => (string) $server->id, 'model' => 'M2'];

        DB::table('project_portfolio_settings')->insert([
            'node_id'    => self::NODE_A,
            'server_id'  => (string) $server->id,
            'model'      => 'M2',
            'changed_at' => '2026-12-01 08:00:00',
            'created_at' => '2026-12-01 08:00:00',
            'updated_at' => '2026-12-01 08:00:00',
        ]);
        $before = $this->snapshot();

        $response = match ($route) {
            'show'       => $this->getJson($this->api('/settings/analysis-model')),
            'update'     => $this->putJson($this->api('/settings/analysis-model'), $choice),
            'clear'      => $this->deleteJson($this->api('/settings/analysis-model')),
            'test'       => $this->postJson($this->api('/settings/analysis-model/test'), $choice),
            'testResult' => $this->getJson($this->api('/settings/analysis-model/test')),
        };

        $response->assertStatus(401);
        $this->assertStringNotContainsString('M2', (string) $response->getContent(), 'nothing of the setting is shown');
        $this->assertSame($before, $this->snapshot(), 'nothing changed');
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'settings'    => DB::table('project_portfolio_settings')->get()->map(fn ($r) => (array) $r)->all(),
            'model_tests' => DB::table('project_portfolio_model_tests')->count(),
            'jobs'        => DB::table('jobs')->count(),
        ];
    }
}
