<?php

namespace Tests\Feature\Upgrade;

use Carbon\Carbon;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\RecordingMultiChain;
use Tests\Support\StandInProcess;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * What this line publishes for a bridged row equals what the Laravel 11
 * line published for the same row (tests/Fixtures/upgrade/replicated-payloads.json).
 *
 * Each fixture row is saved through Eloquent with its own id, at the
 * fixture's save instant, its datetimes set as UTC Carbon values, then soft
 * deleted at the fixture's delete instant in the fixture's order. Each save
 * and delete publishes once, under the row's id, to the model's stream, and
 * the published JSON text (key order, number forms and escapes included)
 * equals the recorded one.
 *
 * The bridged models are found by reflection, so a model that starts using
 * the bridge without a fixture row fails here.
 *
 * And while a scan, a describe run, a change note, a pull and a node
 * settings save run, the package publishes to its two bridged streams
 * only: its per-node tables never publish.
 */
class ReplicatedPayloadGoldenTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;

    /** The streams the package's bridged models publish to. */
    private const BRIDGED_STREAMS = ['project_portfolio_change_notes', 'project_portfolio_projects'];

    private ?PullRepoBuilder $repos = null;

    protected function tearDown(): void
    {
        $root = $this->repos?->root();
        try {
            Carbon::setTestNow();
            $this->stopStandIns();
            $this->repos?->cleanup();
            if ($root !== null) {
                $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function every_bridged_row_publishes_what_laravel_11_published(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        $this->assertSame(self::bridgedModelsByReflection(), $fixture['bridged_models'], 'the bridged models are the ones the fixture covers');
        $covered = array_values(array_unique(array_column($fixture['rows'], 'model')));
        sort($covered);
        $this->assertSame(self::bridgedModelsByReflection(), $covered, 'every bridged model has a fixture row');

        $bridge = $this->enableRecordingBridge();
        $byName = [];
        foreach ($fixture['rows'] as $row) {
            $byName[$row['name']] = $row;
        }

        Carbon::setTestNow(Carbon::parse($fixture['save_instant'], 'UTC'));
        $saved = [];
        foreach ($fixture['rows'] as $row) {
            $bridge->reset();
            /** @var Model $model */
            $model = new $row['model']();
            foreach (self::inSetOrder($row) as $key => $value) {
                $model->setAttribute($key, in_array($key, $row['datetime_attributes'], true) && $value !== null
                    ? Carbon::parse($value, 'UTC')
                    : $value);
            }
            $model->save();
            $saved[$row['name']] = $model;

            $this->assertPublishedAsOnLaravel11($bridge, $model, $row['published'], "the save of {$row['name']}");
        }

        Carbon::setTestNow(Carbon::parse($fixture['delete_instant'], 'UTC'));
        $this->assertEqualsCanonicalizing(array_keys($byName), $fixture['delete_order'], 'premise: every row is soft deleted once');
        foreach ($fixture['delete_order'] as $name) {
            $bridge->reset();
            $model = $saved[$name];
            $model->delete();
            $this->assertTrue($model->trashed(), "premise: {$name} is soft deleted");

            $this->assertPublishedAsOnLaravel11($bridge, $model, $byName[$name]['deleted'], "the soft delete of {$name}");
        }
    }

    #[Test]
    public function a_scan_a_describe_run_a_note_a_pull_and_a_node_settings_save_publish_only_to_the_bridged_streams(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        $owner = $this->makeUser();
        [$standIn] = $this->chosenStandIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('Two commits arrived.')]);

        // Only the package's own work is recorded from here on.
        $bridge = $this->enableRecordingBridge();

        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $pusher = $this->repos->pusher($remote);
        $id = $this->addPullRepo($this->repos, $dir, $owner);
        $this->describedFirst($id, $standIn);
        $this->assertNotNull($this->projectRow($id)['description'], 'premise: the describe run described the project');

        $this->repos->pushCommits($pusher, 2);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->postPullNow($id, $owner)->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'premise: the pull ran');

        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->runScan();
        $this->assertSame($this->repos->head($pusher), $this->locationRow($id)['head_oid'], 'premise: the scan checked the pulled head');
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the change starts a run');
        $this->assertNoFailedJobs();
        $this->assertCount(1, $this->notesOf($id), 'premise: a change note was written');

        $this->actingAs($owner)->putJson($this->api('/settings/node/scan_interval_minutes'), ['value' => 25])->assertStatus(200);
        $this->assertSame(1, DB::table('project_portfolio_node_settings')->where('node_id', self::NODE_A)->count(), 'premise: the node settings were saved');

        $ours = array_values(array_filter(
            $bridge->published,
            static fn (array $item): bool => str_starts_with($item['stream'], 'project_portfolio') || str_starts_with((string) ($item['entry']['tableName'] ?? ''), 'project_portfolio'),
        ));
        $this->assertNotEmpty($ours, 'premise: the journey published');
        $streams = array_values(array_unique(array_map(static fn (array $item): string => $item['stream'], $ours)));
        sort($streams);
        $this->assertSame(self::BRIDGED_STREAMS, $streams, 'the package publishes to its two bridged streams, both used, and to no other');
        foreach ($ours as $item) {
            $this->assertSame($item['stream'], $item['entry']['tableName'] ?? null, 'each item names its own stream\'s table');
        }
    }

    /** The one publish $bridge recorded equals $expected, recorded on Laravel 11. */
    private function assertPublishedAsOnLaravel11(RecordingMultiChain $bridge, Model $model, array $expected, string $what): void
    {
        $this->assertCount(1, $bridge->published, "{$what} publishes once");
        $publish = $bridge->published[0];
        $this->assertSame($expected['stream'], $publish['stream'], "{$what} publishes to the same stream");
        $this->assertSame($model->stream, $publish['stream'], "{$what} publishes to the model's stream");
        $this->assertSame($expected['key'], $publish['key'], "{$what} publishes under the same key");
        $this->assertSame($expected['raw'], $publish['raw'], "{$what} publishes the same JSON text");
        $this->assertSame($expected['tableName'], $publish['entry']['tableName'] ?? null, "{$what} names the same table");
        $this->assertSame(
            json_encode($expected['tableData'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode(self::sortedKeys($publish['entry']['tableData'] ?? null), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            "{$what} publishes the same tableData",
        );
    }

    /**
     * The models in src/Models that use the bridge trait, sorted (the path
     * derived from this file's location).
     *
     * @return list<class-string>
     */
    private static function bridgedModelsByReflection(): array
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Models/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\ProjectPortfolio\\Models\\'.basename($file, '.php');
            if (in_array(EloquentMultiChainBridge::class, class_uses_recursive($class), true)) {
                $found[] = $class;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * The row's attributes in the order they were set on Laravel 11. The
     * fixture stores objects with sorted keys; the order the attributes were
     * set in (which is the order the bridge publishes them in) is the order
     * of the recorded payload's keys.
     *
     * @return array<string, mixed>
     */
    private static function inSetOrder(array $row): array
    {
        $published = array_keys(json_decode($row['published']['raw'], true)['tableData']);
        $ordered = [];
        foreach ($published as $key) {
            if (array_key_exists($key, $row['attributes'])) {
                $ordered[$key] = $row['attributes'][$key];
            }
        }

        return $ordered + $row['attributes'];
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortedKeys(...), $value);
    }
}
