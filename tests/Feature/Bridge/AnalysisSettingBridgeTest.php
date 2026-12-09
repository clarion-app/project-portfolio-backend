<?php

namespace Tests\Feature\Bridge;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The analysis model setting and its tests stay on their node: with the
 * recording bridge on, saving, clearing, requesting a test and running the
 * test job publish nothing of this package, and no project record changes.
 *
 * llm-client's own bridged rows (its usage and cost summaries) are its
 * business, so only this package's streams and the setting's and test's own
 * values are searched for.
 */
class AnalysisSettingBridgeTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    private ?ModelStandIn $standIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        $this->standIn?->stop();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function saving_clearing_and_testing_publish_nothing_and_change_no_project(): void
    {
        $user = $this->makeUser();
        $dir = $this->fixtures->plainDir('described-later');
        file_put_contents($dir.'/README.md', "# A project\n");
        $projectId = $this->addAndCheck($dir, $user);

        $this->standIn = ModelStandIn::start();
        $server = $this->standIn->register('Bridge S', ['bridge-model-1', 'bridge-model-2']);
        $this->standIn->answer(ModelStandIn::ok('OK'));

        $projectsBefore = $this->rows('project_portfolio_projects');
        $locationsBefore = $this->rows('project_portfolio_locations');

        $bridge = $this->enableRecordingBridge();
        Carbon::setTestNow(Carbon::now()->addMinute());

        // Save, test the saved choice, run the test, clear.
        $this->actingAs($user)->putJson($this->api('/settings/analysis-model'), [
            'server_id' => (string) $server->id,
            'model'     => 'bridge-model-1',
        ])->assertStatus(200);
        $this->assertSame(1, DB::table('project_portfolio_settings')->whereNotNull('server_id')->count(), 'premise: the choice was saved');

        $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => 'bridge-model-2',
        ])->assertStatus(202);
        $this->workQueueOnce();
        $this->assertSame('succeeded', DB::table('project_portfolio_model_tests')->value('state'), 'premise: the test ran');
        $this->assertCount(1, $this->standIn->requests(), 'premise: the test reached the server');

        $this->actingAs($user)->deleteJson($this->api('/settings/analysis-model'))->assertStatus(200);
        $this->assertSame(0, DB::table('project_portfolio_settings')->whereNotNull('server_id')->count(), 'premise: the choice was cleared');

        $ours = array_values(array_filter($bridge->streams(), fn (string $s) => str_starts_with($s, 'project_portfolio')));
        $this->assertSame([], $ours, 'nothing is published to the package\'s streams');

        $published = $bridge->allPayloadText();
        foreach (['project_portfolio_settings', 'project_portfolio_model_tests', $projectId] as $value) {
            $this->assertStringNotContainsString($value, $published, "no published payload carries {$value}");
        }

        $this->assertSame($projectsBefore, $this->rows('project_portfolio_projects'), 'no project record changed');
        $this->assertSame($locationsBefore, $this->rows('project_portfolio_locations'), 'no location row changed');
        $this->assertNoFailedJobs();
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        $rows = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        $this->assertNotEmpty($rows, "premise: {$table} has rows");

        return $rows;
    }
}
