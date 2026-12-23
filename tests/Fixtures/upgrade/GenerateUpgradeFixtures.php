<?php

namespace Tests\Fixtures\upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Assistant\AssistantOffering;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Notes\ChangeNotes;
use ClarionApp\ProjectPortfolio\Notes\NoteWriter;
use ClarionApp\ProjectPortfolio\Settings\LocationRules;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\RecordingMultiChain;
use Tests\Support\SavedStateJourney;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeRepositories;
use Tests\Support\UuidShape;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\TestCase;

/**
 * Writes the JSON fixtures in this directory, which record what the Laravel 11
 * line of this package generates, publishes, answers and stores, so tests can
 * check that a later framework line still reads and treats the same data the
 * same way. Tests read them through Tests\Support\UpgradeFixtures.
 *
 * This is not a test: the file name does not end in Test.php and no
 * phpunit.xml test suite lists this directory, so `composer test`,
 * `composer test:real-db` and `phpunit tests/` never collect it. Run it by
 * path, on the Laravel 11 harness only, and never to make a failing test pass:
 *
 *     ./vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter <method>
 *
 * There is one method per fixture file, and each writes only its own file.
 * Some files hold random values (ordered ids), so always name one method with
 * --filter: a whole-class run would rewrite every file. A file is regenerated
 * only on Laravel 11, and only when a model gains a column.
 *
 * Everything runs inside the test application, on the fast suite's
 * hand-declared SQLite :memory: schema; no migration is run. The clock is
 * frozen at UpgradeFixtures::CAPTURE_INSTANT and the application key is
 * UpgradeFixtures::APP_KEY.
 */
class GenerateUpgradeFixtures extends TestCase
{
    use DescribeJourney;
    use GeneratesApiDescription {
        getPackageProviders as apiDescriptionProviders;
    }
    use SavedStateJourney;
    use ScanChecks;

    /** Set by operations() before it rebuilds the application with the API description's providers. */
    private bool $describingApi = false;

    /** How many ids of each generator legacy-ids.json holds. */
    private const LEGACY_ID_COUNT = 300;

    /**
     * Refuses any framework line but 11, then loads the array session handler
     * once with deprecations silenced, before any application exists in this
     * process. On PHP 8.6 its first load raises a create_sid() deprecation,
     * which Laravel 11's error handler turns into an exception; the signed-in
     * requests the methods make would otherwise meet it.
     */
    public static function setUpBeforeClass(): void
    {
        $major = (int) explode('.', Application::VERSION)[0];
        if ($major !== 11) {
            throw new AssertionFailedError('The upgrade fixtures are captured on the Laravel 11 harness only; this is Laravel '.Application::VERSION.'.');
        }

        $reporting = error_reporting();
        error_reporting($reporting & ~E_DEPRECATED);
        try {
            class_exists(\Illuminate\Session\ArraySessionHandler::class);
        } finally {
            error_reporting($reporting);
        }

        parent::setUpBeforeClass();
    }

    protected function getPackageProviders($app): array
    {
        return $this->describingApi ? $this->apiDescriptionProviders($app) : parent::getPackageProviders($app);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * legacy-ids.json: the ids this line's generators give.
     *
     * `comb`: ids from DescriptionRequest's own generator (the framework's
     * ordered "COMB" v4 on Laravel 11), with microtime(true) read around the
     * loop. `uuid7`: ids from Str::uuid7() in one tight loop, the ids a
     * later-line node without an ordered-id generator would store.
     * `model_test`: one id from ModelTest's own generator, and one
     * project_portfolio_model_tests row exactly as the production path stores
     * it (the setting saved over HTTP, then a test requested over HTTP,
     * which inserts the row with Str::uuid()). `hand_set` holds the same row
     * with its id replaced by the generator's id: no production path stores a
     * framework-generated id there, so this is the one value set by hand.
     */
    #[Test]
    public function legacy_ids(): void
    {
        $before = microtime(true);
        $comb = [];
        for ($i = 0; $i < self::LEGACY_ID_COUNT; $i++) {
            $comb[] = (new DescriptionRequest())->newUniqueId();
        }
        $after = microtime(true);

        $uuid7 = [];
        for ($i = 0; $i < self::LEGACY_ID_COUNT; $i++) {
            $uuid7[] = (string) Str::uuid7();
        }

        foreach ($comb as $id) {
            $this->assertSame(4, UuidShape::versionNibble($id), "COMB id {$id} is version 4");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "COMB id {$id} has the RFC 4122 variant");
            $this->assertTrue(UuidShape::combPrefixIsNear($id, $before, $after), "COMB id {$id} carries the capture time");
        }
        $this->assertCount(self::LEGACY_ID_COUNT, array_unique($comb), 'the COMB ids are distinct');

        $sorted = $uuid7;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $uuid7, 'the v7 ids made in one loop ascend');
        $this->assertCount(self::LEGACY_ID_COUNT, array_unique($uuid7), 'the v7 ids are distinct');
        foreach ($uuid7 as $id) {
            $this->assertSame(7, UuidShape::versionNibble($id), "v7 id {$id} is version 7");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "v7 id {$id} has the RFC 4122 variant");
        }
        $this->assertLessThan(0, strcmp(max($uuid7), min($comb)), 'every v7 id sorts before every COMB id as text');

        $modelTestBefore = microtime(true);
        $modelTestId = (new ModelTest())->newUniqueId();
        $modelTestAfter = microtime(true);
        $this->assertSame(4, UuidShape::versionNibble($modelTestId));
        $this->assertTrue(UuidShape::combPrefixIsNear($modelTestId, $modelTestBefore, $modelTestAfter), 'the model test id carries the capture time');

        $stored = $this->storedModelTestRow();
        $this->assertSame(ModelTest::QUEUED, $stored['state'], 'premise: the stored row is queued');
        $this->assertTrue(UuidShape::hasNoTimePrefix($stored['id'], microtime(true)), 'premise: the production path stores a random v4 id');

        $this->writeFixture('legacy-ids.json', [
            'captured_on' => self::capturedOn(),
            'comb'        => [
                'generator'        => DescriptionRequest::class.'::newUniqueId()',
                'ids'              => $comb,
                'microtime_after'  => $after,
                'microtime_before' => $before,
            ],
            'uuid7' => [
                'generator' => Str::class.'::uuid7()',
                'ids'       => $uuid7,
            ],
            'model_test' => [
                'generator'        => ModelTest::class.'::newUniqueId()',
                'id'               => $modelTestId,
                'microtime_after'  => $modelTestAfter,
                'microtime_before' => $modelTestBefore,
                'stored_row'       => $stored,
                'hand_set'         => [
                    'reason' => 'The stored row with its id replaced by the model generator\'s id and its state queued. No production path stores a framework-generated id in project_portfolio_model_tests (the request inserts Str::uuid()), so this row stands for one saved through Eloquent without an id.',
                    'row'    => ['id' => $modelTestId, 'state' => ModelTest::QUEUED] + $stored,
                ],
            ],
        ]);
    }

    /**
     * package-ids.json: the name-based ids this package derives. Location
     * keys for three fixed (node id, real path) pairs, one path with
     * multibyte characters and one of 4 000 bytes; change-note ids for three
     * fixed attempt ids. Both are public static entry points.
     */
    #[Test]
    public function package_ids(): void
    {
        $long = '/srv/projects/';
        while (strlen($long) < 4000 - 1) {
            $long .= 'segment-'.strlen($long).'/';
        }
        $long = substr($long, 0, 3999);
        $long = rtrim($long, '/');
        $long .= str_repeat('x', 4000 - strlen($long));
        $this->assertSame(4000, strlen($long), 'premise: the long path is 4 000 bytes');

        $pairs = [
            ['node_id' => '11111111-1111-4111-8111-111111111111', 'real_path' => '/srv/projects/alpha'],
            ['node_id' => '22222222-2222-4222-8222-222222222222', 'real_path' => '/home/ünïcødé/プロジェクト/données-📦'],
            ['node_id' => '33333333-3333-4333-8333-333333333333', 'real_path' => $long],
        ];
        $locationKeys = [];
        foreach ($pairs as $pair) {
            $key = LocationKey::for($pair['node_id'], $pair['real_path']);
            $this->assertSame(5, UuidShape::versionNibble($key), 'a location key is a v5 id');
            $locationKeys[] = $pair + ['key' => $key];
        }
        $this->assertNotSame(strlen($pairs[1]['real_path']), mb_strlen($pairs[1]['real_path']), 'premise: the second path has multibyte characters');

        $noteIds = [];
        foreach (['0f8fad5b-d9cb-469f-a165-70867728950e', '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'c56a4180-65aa-42ec-a945-5fd21dec0538'] as $attemptId) {
            $noteId = NoteWriter::noteId($attemptId);
            $this->assertSame(5, UuidShape::versionNibble($noteId), 'a note id is a v5 id');
            $noteIds[] = ['attempt_id' => $attemptId, 'note_id' => $noteId];
        }

        $this->writeFixture('package-ids.json', [
            'captured_on'   => self::capturedOn(),
            'location_keys' => $locationKeys,
            'note_ids'      => $noteIds,
        ]);
    }

    /**
     * replicated-payloads.json: what the bridged models publish.
     *
     * The bridged models are found by reflection over src/Models (a model
     * with the bridge trait and no rows here fails the capture). Each row is
     * saved through Eloquent with the bridge on and a recording stand-in for
     * MultiChain, in the listed order (projects before the note), and the
     * one publish its save made is decoded; then each row is soft deleted,
     * in the listed delete order, one minute later, and that publish is
     * decoded too.
     *
     * Per row: `attributes` holds the values as set, `datetime_attributes`
     * the keys whose value was set as a Carbon parsed from that string in
     * UTC (with microseconds where given; the rest are set as they are),
     * `published` the {stream, key, tableName, tableData} of the create and
     * `deleted` that of the soft delete. Each publish keeps `raw`, the JSON
     * text exactly as the bridge encoded it (key order and number and string
     * forms included), beside the decoded tableName and tableData, whose
     * keys this file sorts like every other object.
     */
    #[Test]
    public function replicated_payloads(): void
    {
        $bridge = $this->enableRecordingBridge();

        $bridged = self::bridgedModels();
        $rows = self::replicatedRows();
        $covered = array_values(array_unique(array_column($rows, 'model')));
        sort($covered);
        $this->assertSame($bridged, $covered, 'every bridged model has rows, and every row is of a bridged model');

        $saved = [];
        $rowsByName = [];
        foreach ($rows as $row) {
            $bridge->reset();
            /** @var Model $model */
            $model = new $row['model']();
            foreach ($row['attributes'] as $key => $value) {
                $model->setAttribute($key, in_array($key, $row['datetime_attributes'], true) && $value !== null
                    ? Carbon::parse($value, 'UTC')
                    : $value);
            }
            $model->save();

            $saved[$row['name']] = $model;
            $published = $this->onePublish($bridge, $model, "the save of {$row['name']}");
            $this->assertSame($row['attributes']['id'], $published['key'], "{$row['name']} is published under its own id");
            $row['published'] = $published;
            $rowsByName[$row['name']] = $row;
        }

        Carbon::setTestNow(UpgradeFixtures::captureInstant()->addMinute());
        foreach (self::REPLICATED_DELETE_ORDER as $name) {
            $bridge->reset();
            $model = $saved[$name];
            $model->delete();
            $this->assertTrue($model->trashed(), "premise: {$name} is soft deleted");
            $rowsByName[$name]['deleted'] = $this->onePublish($bridge, $model, "the soft delete of {$name}");
        }
        $this->assertSame(array_column($rows, 'name'), array_keys($rowsByName), 'premise: rows keep their save order');
        $deleteOrder = self::REPLICATED_DELETE_ORDER;
        sort($deleteOrder);
        $names = array_column($rows, 'name');
        sort($names);
        $this->assertSame($names, $deleteOrder, 'premise: every row is soft deleted once');

        $this->writeFixture('replicated-payloads.json', [
            'bridged_models'   => $bridged,
            'captured_on'      => self::capturedOn(),
            'delete_instant'   => UpgradeFixtures::captureInstant()->addMinute()->format('Y-m-d H:i:s'),
            'delete_order'     => self::REPLICATED_DELETE_ORDER,
            'publish_shape'    => 'MultiChain::publish(stream, tableData.id, bin2hex(json_encode([tableName, tableData])))',
            'rows'             => array_values($rowsByName),
            'save_instant'     => UpgradeFixtures::CAPTURE_INSTANT,
        ]);
    }

    /**
     * saved-state.json: rows as this line stores them, for a test that reads
     * them back and lets the scheduled commands carry on from them.
     *
     * Built by Tests\Support\SavedStateJourney::buildSavedState(), through
     * the package's own paths over 30 hours before the capture instant,
     * against real git repositories (local bare remotes, fixed author and
     * dates) and a stand-in model server:
     *
     * - scan: locations due (every one not checked in the last scan
     *   interval), one whose claim was taken and never released (a run that
     *   died; ScanClaims::claim() is the scan's own claim), one whose check
     *   fails and was last checked five minutes before (its next check is
     *   one interval later), and one paused over HTTP;
     * - pull: one pulled 70 minutes before (due again), one whose remote
     *   cannot be reached (in its back-off), one interrupted while it
     *   updated (git's index lock held past the update limit, the suite's
     *   git-lock-on-merge wrapper), and one queued under a token whose job
     *   was lost (its queue row deleted);
     * - analysis: a lane that backed off after a server failure five hours
     *   before and whose last queued job was lost 20 minutes before, ledger
     *   rows 30 hours old and 3 hours old, a project whose README (description
     *   material) changed after its description, and a plain project owed
     *   a note (its listing and starting point set by its first check);
     * - a model test queued 30 minutes before whose job was lost, and one
     *   that succeeded;
     * - node settings saved on this node, and an allowed-location list
     *   saved as [] on node B.
     *
     * Then the package's tables and the rows they name in llm-client's and
     * backend's tables are dumped raw in insertion order (`tables`), with
     * the directories as a recipe (`directory_root`, `directories`, see
     * Tests\Support\UpgradeRepositories; the recipe rebuilds the final tree,
     * which the capture checks against the tree the paths left), the
     * configuration in effect (`config`) and the ids the states belong to
     * (`states`).
     */
    #[Test]
    public function saved_state(): void
    {
        $root = self::directoryRoot('saved-state');
        $controls = [];

        try {
            $this->captureSavedState($root, $controls);
        } finally {
            $this->stopStandIns();
            config(['project-portfolio.git_binary' => 'git']);
            foreach ($controls as $control) {
                @unlink($control);
            }
            UpgradeRepositories::remove($root);
            UpgradeRepositories::remove($root.'-rebuilt');
            @rmdir(dirname($root));
        }
    }

    /** @param list<string> $controls wrapper control files written, removed by the caller */
    private function captureSavedState(string $root, array &$controls): void
    {
        ['config' => $config, 'recipe' => $fullRecipe, 'ids' => $ids, 'server' => $server, 'owner' => $owner, 'succeeded' => $succeeded, 'abandoned' => $abandoned] = $this->buildSavedState($root, $controls);
        $tables = $this->dumpTables(self::SAVED_STATE_TABLES);

        $this->assertRecipeRebuildsTree($root, $fullRecipe, array_keys($ids));

        $this->writeFixture('saved-state.json', [
            'captured_on'    => self::capturedOn(),
            'config'         => $config,
            'directories'    => $fullRecipe,
            'directory_root' => $root,
            'hand_set'       => [],
            'node_id'        => self::NODE_A,
            'now'            => UpgradeFixtures::CAPTURE_INSTANT,
            'states'         => [
                'model_server_id'       => (string) $server->id,
                'model_tests'           => ['abandoned' => (string) $abandoned->id, 'succeeded' => (string) $succeeded->id],
                'owner'                 => (string) $owner->id,
                'projects'              => $ids,
            ],
            'tables'         => $tables,
        ]);
    }

    /**
     * responses.json: what the GET routes answer.
     *
     * The state is built through the package's own paths over three hours
     * before the capture instant: allowed locations configured and then
     * saved over HTTP, a scan interval saved and a pull interval left to the
     * configuration, the analysis model chosen over HTTP against a stand-in
     * model server, two projects of the owner and one of another user added
     * over HTTP and checked by their queued jobs, a describe sweep and its
     * jobs, change notes created as the note writer creates them (22 on one
     * project, so a page boundary falls between two notes with the same
     * written_at), and model tests requested over HTTP, one per shown state.
     * Then every table a GET reads is dumped raw in insertion order
     * (`tables`), with the directories the rows point at as a recipe
     * (`directory_root`, `directories`, see Tests\Support\UpgradeRepositories)
     * and the configuration set (`config`), and each GET route is requested
     * as a named user (`requests`: method, uri, as, status, the raw body and
     * its decoded JSON). Values no package path writes are under `hand_set`.
     */
    #[Test]
    public function responses(): void
    {
        $root = self::directoryRoot('responses');
        $recipe = self::responseDirectories();
        UpgradeRepositories::build($root, $recipe);

        try {
            $this->captureResponses($root, $recipe);
        } finally {
            $this->stopStandIns();
            UpgradeRepositories::remove($root);
            @rmdir(dirname($root));
        }
    }

    /** @param list<list<mixed>> $recipe */
    private function captureResponses(string $root, array $recipe): void
    {
        $capture = UpgradeFixtures::captureInstant();
        $config = [
            'project-portfolio.allowed_roots'         => $root.'/allowed-a',
            'project-portfolio.pull_interval_minutes' => 90,
        ];
        config($config);

        Carbon::setTestNow($capture->copy()->subHours(3));
        $owner = $this->makeUser(['name' => 'Fixture Owner', 'email' => 'owner@example.test']);
        $other = $this->makeUser(['name' => 'Fixture Other', 'email' => 'other@example.test']);
        $testers = [];
        foreach (['queued', 'running', 'failed', 'abandoned'] as $state) {
            $testers[$state] = $this->makeUser(['name' => "Fixture Tester {$state}", 'email' => "tester-{$state}@example.test"]);
        }

        [, $server] = $this->chosenStandIn([], 'model-one', ['model-one', 'model-two'], 'Stand-in server');
        $failing = $this->standIn();
        $failingServer = $failing->register('Failing server', ['model-x']);
        $failing->script(ModelStandIn::status(401));

        $this->actingAs($owner)->postJson($this->api('/settings/node/allowed-locations'), ['path' => $root.'/allowed-b'])->assertStatus(200);
        $this->actingAs($owner)->putJson($this->api('/settings/node/scan_interval_minutes'), ['value' => 30])->assertStatus(200);

        $alpha = $this->add($root.'/allowed-a/alpha', $owner);
        $beta = $this->add($root.'/allowed-a/beta', $owner);
        $foreign = $this->add($root.'/allowed-a/foreign', $other);
        $this->workUntilEmpty();
        foreach ([$alpha, $beta, $foreign] as $id) {
            $this->assertNotNull($this->locationRow($id)['last_checked_at'], "premise: project {$id} was checked");
        }

        Carbon::setTestNow($capture->copy()->subHours(2));
        $this->describeAndWork();
        $this->assertNotNull($this->projectRow($alpha)['description'], 'premise: the describe run described alpha');

        $noteTimes = [];
        for ($i = 0; $i < 22; $i++) {
            // Notes 19 and 20 (0-based, newest first) share their written_at,
            // so the first page ends between them.
            $minutes = 60 + 7 * ($i >= 20 ? $i - 1 : $i);
            $noteTimes[] = $capture->copy()->subMinutes($minutes);
        }
        $this->assertEquals($noteTimes[19], $noteTimes[20], 'premise: the notes on both sides of the boundary share their time');
        foreach ($noteTimes as $i => $writtenAt) {
            $this->createNote($alpha, $owner, sprintf('0a000000-0000-4000-8000-%012d', $i), $writtenAt, "Change note {$i} on alpha: \"quoted\" a/b — ünïcødé.");
        }
        $this->createNote($beta, $owner, '0b000000-0000-4000-8000-000000000001', $capture->copy()->subMinutes(90), 'The only change note on beta.');

        Carbon::setTestNow($capture->copy()->subMinutes(30));
        $this->requestModelTest($owner, (string) $server->id, 'model-one');
        $this->workUntilEmpty();
        $this->requestModelTest($testers['failed'], (string) $failingServer->id, 'model-x');
        $this->workUntilEmpty();

        Carbon::setTestNow($capture->copy()->subMinutes(20));
        $this->requestModelTest($testers['abandoned'], (string) $server->id, 'model-two');

        Carbon::setTestNow($capture->copy()->subMinute());
        $this->requestModelTest($testers['queued'], (string) $server->id, 'model-one');
        $running = $this->requestModelTest($testers['running'], (string) $server->id, 'model-two');
        $runningAt = $capture->copy()->subSeconds(30);
        ModelTest::query()->whereKey($running)->firstOrFail()->fill([
            'state'      => ModelTest::RUNNING,
            'token'      => null,
            'started_at' => $runningAt,
        ])->save();

        $node = [
            'node_id'        => self::NODE_A,
            'name'           => 'Fixture workstation',
            'backend_url'    => 'http://workstation.example.test',
            'wallet_address' => null,
            'created_at'     => $capture->copy()->subDays(30)->format('Y-m-d H:i:s'),
            'updated_at'     => $capture->copy()->subDays(30)->format('Y-m-d H:i:s'),
        ];
        DB::table('local_nodes')->insert($node);

        Carbon::setTestNow($capture);
        $tables = $this->dumpTables(self::RESPONSE_TABLES);

        $keyA = LocationRules::key($root.'/allowed-a');
        $keyB = LocationRules::key($root.'/allowed-b');
        $users = ['owner' => $owner, 'other' => $other] + array_combine(
            array_map(static fn (string $state): string => "tester_{$state}", array_keys($testers)),
            array_values($testers),
        );

        $requests = [];
        $get = function (string $as, string $uri) use (&$requests, $users): array {
            $response = $this->actingAs($users[$as])->getJson($this->api($uri));
            $body = (string) $response->getContent();
            $this->assertJson($body, "GET {$uri} as {$as} answers JSON ({$response->getStatusCode()}): ".substr($body, 0, 300));
            $entry = [
                'as'     => $as,
                'body'   => $body,
                'json'   => json_decode($body, true, 512, JSON_THROW_ON_ERROR),
                'method' => 'GET',
                'status' => $response->getStatusCode(),
                'uri'    => $uri,
            ];
            $requests[] = $entry;

            return $entry;
        };

        $get('owner', '/projects');
        $get('owner', "/projects/{$alpha}");
        $get('owner', "/projects/{$beta}");
        $first = $get('owner', "/projects/{$alpha}/change-notes");
        $this->assertCount(ChangeNotes::PAGE, $first['json']['data'], 'premise: the first page is full');
        $this->assertIsString($first['json']['meta']['next_cursor'], 'premise: the first page names the next');
        $second = $get('owner', "/projects/{$alpha}/change-notes?before=".rawurlencode($first['json']['meta']['next_cursor']));
        $this->assertCount(2, $second['json']['data'], 'premise: the second page holds the last two notes');
        $this->assertSame(
            $first['json']['data'][ChangeNotes::PAGE - 1]['written_at'],
            $second['json']['data'][0]['written_at'],
            'premise: the boundary falls between two notes with the same written_at',
        );
        $get('owner', "/projects/{$beta}/change-notes");
        $get('owner', '/settings/analysis-model');
        $get('owner', '/settings/analysis-model/test');
        foreach (array_keys($testers) as $state) {
            $answer = $get("tester_{$state}", '/settings/analysis-model/test');
            $this->assertSame($state, $answer['json']['state'], "premise: the {$state} test is shown {$state}");
        }
        $get('owner', '/settings/node');
        $get('owner', "/settings/node/allowed-locations/{$keyA}/removal");
        $get('owner', "/settings/node/allowed-locations/{$keyB}/removal");
        $get('other', '/projects');
        $get('other', "/projects/{$alpha}");
        $get('other', '/settings/analysis-model/test');

        $ownerTest = array_values(array_filter($requests, static fn (array $r): bool => $r['as'] === 'owner' && $r['uri'] === '/settings/analysis-model/test'));
        $this->assertSame(ModelTest::SUCCEEDED, $ownerTest[0]['json']['state'], 'premise: the owner\'s test succeeded');

        $this->assertSame(self::packageGetRoutes(), self::RESPONSE_ROUTES, 'every GET route of the package is requested');

        $this->writeFixture('responses.json', [
            'captured_on'    => self::capturedOn(),
            'config'         => $config,
            'directories'    => $recipe,
            'directory_root' => $root,
            'hand_set'       => [
                [
                    'reason' => 'backend\'s local_nodes row for this node, which the backend writes when the node is set up; this package only reads its name.',
                    'table'  => 'local_nodes',
                    'row'    => $node,
                ],
                [
                    'reason' => 'The running model test: requested over HTTP, then set to the state its job\'s claim writes (running, token cleared, started_at), because a job cannot be stopped between its claim and its model request here.',
                    'table'  => 'project_portfolio_model_tests',
                    'id'     => $running,
                    'set'    => ['started_at' => $runningAt->format('Y-m-d H:i:s'), 'state' => ModelTest::RUNNING, 'token' => null],
                ],
            ],
            'now'            => UpgradeFixtures::CAPTURE_INSTANT,
            'node_id'        => self::NODE_A,
            'requests'       => $requests,
            'routes'         => self::RESPONSE_ROUTES,
            'tables'         => $tables,
            'users'          => array_map(static fn ($user): string => (string) $user->id, $users),
        ]);
    }

    /**
     * operations.json: the assistant operation list.
     *
     * The node's API description is generated the way llm-client reads it
     * (Tests\Concerns\GeneratesApiDescription: the package's and Scramble's
     * providers in the node's boot order, through the backend's
     * DocumentationService), and for every operation under the package's
     * path prefix, in document order, its operationId, method, path,
     * summary, description and parameters are recorded as the document
     * holds them.
     */
    #[Test]
    public function operations(): void
    {
        $this->describingApi = true;
        $this->useBootOrder(self::NODE_ORDER);

        $operations = [];
        foreach ($this->description()['paths'] ?? [] as $path => $methods) {
            if ($path !== self::PACKAGE_PATH && ! str_starts_with($path, self::PACKAGE_PATH.'/')) {
                continue;
            }
            foreach ($methods as $method => $details) {
                if (! is_array($details) || ! isset($details['operationId'])) {
                    continue;
                }
                $operations[] = [
                    'description' => $details['description'] ?? null,
                    'method'      => strtoupper((string) $method),
                    'operationId' => $details['operationId'],
                    'parameters'  => $details['parameters'] ?? [],
                    'path'        => $path,
                    'summary'     => $details['summary'] ?? null,
                ];
            }
        }

        $offered = array_map(static fn (array $row): string => implode(' ', $row), AssistantOffering::ALLOWED);
        $withSummary = [];
        foreach ($operations as $operation) {
            $key = "{$operation['operationId']} {$operation['method']} {$operation['path']}";
            if ($operation['summary'] !== null && $operation['summary'] !== '') {
                $withSummary[] = $key;
            } else {
                $this->assertStringEndsWith(AssistantOffering::CLOSING, (string) $operation['description'], "{$key} closes with the not-offered sentence");
            }
        }
        sort($offered);
        sort($withSummary);
        $this->assertSame($offered, $withSummary, 'exactly the offered operations carry a summary');
        $this->assertCount(23, $operations, 'premise: the description holds the package\'s twenty-three operations');

        $this->writeFixture('operations.json', [
            'captured_on' => self::capturedOn(),
            'operations'  => $operations,
            'boot_order'  => self::NODE_ORDER,
            'path_prefix' => self::PACKAGE_PATH,
        ]);
    }

    /** The package's GET routes, as requested by responses(). */
    private const RESPONSE_ROUTES = [
        'projects',
        'projects/{id}',
        'projects/{id}/change-notes',
        'settings/analysis-model',
        'settings/analysis-model/test',
        'settings/node',
        'settings/node/allowed-locations/{key}/removal',
    ];

    /** The tables a GET route reads, in the order a test inserts them. */
    private const RESPONSE_TABLES = [
        'users',
        'llm_servers',
        'language_models',
        'local_nodes',
        'project_portfolio_settings',
        'project_portfolio_node_settings',
        'project_portfolio_projects',
        'project_portfolio_locations',
        'project_portfolio_change_notes',
        'project_portfolio_note_listings',
        'project_portfolio_describe_lanes',
        'project_portfolio_description_requests',
        'project_portfolio_model_tests',
    ];

    /** The tables saved_state() dumps, parents first. */
    private const SAVED_STATE_TABLES = [
        'users',
        'llm_servers',
        'language_models',
        'project_portfolio_settings',
        'project_portfolio_node_settings',
        'project_portfolio_projects',
        'project_portfolio_locations',
        'project_portfolio_note_listings',
        'project_portfolio_change_notes',
        'project_portfolio_describe_lanes',
        'project_portfolio_description_requests',
        'project_portfolio_model_tests',
    ];


    /**
     * Builds $recipe at a second root and compares, per project, what a
     * check and a pull read: HEAD, the upstream's commit, the working tree's
     * status, the index lock and the file list. The recipe stands for the
     * tree the capture's paths left only if they agree.
     *
     * @param list<list<mixed>> $recipe
     * @param list<string> $names
     */
    private function assertRecipeRebuildsTree(string $root, array $recipe, array $names): void
    {
        $rebuilt = $root.'-rebuilt';
        $recipeHere = array_map(static function (array $step) use ($root, $rebuilt): array {
            if ($step[0] === 'git') {
                $step[2] = array_map(static fn ($arg): string => str_replace($root, $rebuilt, (string) $arg), $step[2]);
            }

            return $step;
        }, $recipe);
        UpgradeRepositories::build($rebuilt, $recipeHere);

        foreach ($names as $name) {
            $this->assertSame(
                self::treeFacts($root, $name),
                self::treeFacts($rebuilt, $name),
                "the recipe rebuilds projects/{$name} as the capture left it",
            );
        }
    }

    /** @return array<string, mixed> */
    private static function treeFacts(string $root, string $name): array
    {
        $dir = $root.'/projects/'.$name;
        $facts = ['files' => [], 'git' => null];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = substr((string) $file->getPathname(), strlen($dir) + 1);
            if (str_starts_with($relative, '.git/') && $relative !== '.git/index.lock') {
                continue;
            }
            $facts['files'][$relative] = $relative === '.git' ? 'link' : hash_file('sha256', (string) $file->getPathname());
        }
        ksort($facts['files']);
        if (is_dir($dir.'/.git')) {
            $read = static function (array $args) use ($dir): string {
                $process = new \Symfony\Component\Process\Process(array_merge(['git', '-c', 'core.fsmonitor=false'], $args), $dir, ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null', 'GIT_OPTIONAL_LOCKS' => '0']);
                $process->run();

                return trim($process->getOutput());
            };
            $facts['git'] = [
                'head'     => $read(['rev-parse', 'HEAD']),
                'upstream' => $read(['rev-parse', '--verify', '-q', '@{upstream}']),
                'status'   => $read(['status', '--porcelain=v1', '--untracked-files=all']),
                'url'      => $read(['config', 'remote.origin.url']),
            ];
            $facts['git']['url'] = basename($facts['git']['url']);
        }

        return $facts;
    }

    /** The fixed root a fixture's directories are built at (recorded in the fixture). */
    private static function directoryRoot(string $fixture): string
    {
        return sys_get_temp_dir().'/project-portfolio-upgrade-fixtures/'.$fixture;
    }

    /**
     * The directories responses() adds: two allowed locations, two git
     * repositories and one plain directory under the first.
     *
     * @return list<list<mixed>>
     */
    private static function responseDirectories(): array
    {
        return [
            ['dir', 'allowed-a'],
            ['dir', 'allowed-b'],
            ['dir', 'allowed-a/alpha'],
            ['git', 'allowed-a/alpha', ['init', '-q', '-b', 'main']],
            ['file', 'allowed-a/alpha/README.md', "# Alpha\n\nA command-line tool that reads alpha files.\n"],
            ['file', 'allowed-a/alpha/composer.json', "{\"name\": \"acme/alpha\", \"description\": \"Reads alpha files\"}\n"],
            ['file', 'allowed-a/alpha/src/Reader.php', "<?php\n\nclass Reader {}\n"],
            ['git', 'allowed-a/alpha', ['add', '-A']],
            ['git', 'allowed-a/alpha', ['commit', '-q', '-m', 'Add the "alpha" reader — ünïcødé']],
            ['dir', 'allowed-a/beta'],
            ['file', 'allowed-a/beta/README.md', "# Beta\n\nNotes and drafts.\n"],
            ['file', 'allowed-a/beta/notes/draft.md', "A draft.\n"],
            ['dir', 'allowed-a/foreign'],
            ['git', 'allowed-a/foreign', ['init', '-q', '-b', 'main']],
            ['file', 'allowed-a/foreign/README.md', "# Foreign\n"],
            ['git', 'allowed-a/foreign', ['add', '-A']],
            ['git', 'allowed-a/foreign', ['commit', '-q', '-m', 'initial']],
        ];
    }

    /** A change note created the way the note writer creates one (id from its attempt id). */
    private function createNote(string $projectId, User $owner, string $attemptId, Carbon $writtenAt, string $text): void
    {
        ChangeNote::query()->create([
            'id'           => NoteWriter::noteId($attemptId),
            'user_id'      => (string) $owner->id,
            'project_id'   => $projectId,
            'text'         => $text,
            'written_at'   => $writtenAt,
            'period_start' => $writtenAt->copy()->subMinutes(45),
            'period_end'   => $writtenAt->copy()->subMinute(),
            'model'        => 'model-one',
            'change_kind'  => 'commits',
        ]);
    }

    /** POST settings/analysis-model/test as $user (202); returns the test's id. */
    private function requestModelTest(User $user, string $serverId, string $model): string
    {
        $response = $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => $serverId,
            'model'     => $model,
        ]);
        $response->assertStatus(202);

        return (string) $response->json('id');
    }

    /**
     * Every row of each table, raw, in insertion order (SQLite's rowid).
     *
     * @param list<string> $tables
     * @return list<array{table: string, rows: list<array<string, mixed>>}>
     */
    private function dumpTables(array $tables): array
    {
        return array_map(static fn (string $table): array => [
            'rows'  => DB::table($table)->orderByRaw('rowid')->get()->map(static fn ($row): array => (array) $row)->all(),
            'table' => $table,
        ], $tables);
    }

    /** @return list<string> the package's GET routes (without the prefix), in route order */
    private static function packageGetRoutes(): array
    {
        $prefix = 'api/clarion-app/project-portfolio/';
        $found = [];
        foreach (app('router')->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), $prefix)) {
                $found[] = substr($route->uri(), strlen($prefix));
            }
        }

        return $found;
    }

    /** The order replicated_payloads() soft deletes its rows in. */
    private const REPLICATED_DELETE_ORDER = ['note', 'project_fresh', 'project_plain', 'project_git_detached', 'project_git'];

    /** @return list<class-string> the models in src/Models that use the bridge trait, sorted */
    private static function bridgedModels(): array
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
     * The one publish a save or delete made, decoded.
     *
     * @return array{key: string, raw: string, stream: string, tableData: array<string, mixed>, tableName: string}
     */
    private function onePublish(RecordingMultiChain $bridge, Model $model, string $what): array
    {
        $this->assertCount(1, $bridge->published, "{$what} publishes once");
        $publish = $bridge->published[0];
        $this->assertSame($model->stream, $publish['stream'], "{$what} publishes to the model's stream");
        $this->assertIsArray($publish['entry'], "{$what} publishes a JSON object");
        $this->assertSame(['tableName', 'tableData'], array_keys($publish['entry']), "{$what} publishes tableName and tableData");
        $this->assertSame($model->getTable(), $publish['entry']['tableName']);

        return [
            'key'       => $publish['key'],
            'raw'       => $publish['raw'],
            'stream'    => $publish['stream'],
            'tableData' => $publish['entry']['tableData'],
            'tableName' => $publish['entry']['tableName'],
        ];
    }

    /**
     * The rows replicated_payloads() saves, in save order: four projects
     * (git on a branch, git detached, plain, and one as an add leaves it
     * before its first check) and one change note. Values have the types
     * the add, scan, describe and pull paths give them; datetimes are set as
     * Carbon (see datetime_attributes), the description time with
     * microseconds.
     *
     * @return list<array{name: string, model: class-string, attributes: array<string, mixed>, datetime_attributes: list<string>}>
     */
    private static function replicatedRows(): array
    {
        $user = 'b6f1c0de-3c1a-4e55-9a4b-2f6d7e8a9b01';
        $projectDates = ['first_seen_at', 'last_change_at', 'git_uncommitted_since', 'git_last_commit_at', 'plain_newest_mtime', 'description_at'];
        $epoch = UpgradeFixtures::captureInstant()->getTimestampMs();
        $gitNulls = [
            'git_branch' => null, 'git_detached' => false, 'git_has_upstream' => false, 'git_ahead' => null,
            'git_behind' => null, 'git_uncommitted' => null, 'git_uncommitted_since' => null,
            'git_last_commit_at' => null, 'git_last_commit_subject' => null, 'git_commits_7d' => null,
            'git_commits_30d' => null,
        ];

        return [
            [
                'name'                => 'project_git',
                'model'               => Project::class,
                'datetime_attributes' => $projectDates,
                'attributes'          => [
                    'id'                      => 'c0a8f2d4-6b1e-4f3a-9c2d-7e5f1a2b3c01',
                    'user_id'                 => $user,
                    'node_id'                 => self::NODE_A,
                    'location_key'            => LocationKey::for(self::NODE_A, '/srv/projects/alpha'),
                    'holder_epoch'            => $epoch,
                    'name'                    => 'alpha',
                    'directory_name'          => 'alpha',
                    'kind'                    => 'git',
                    'languages'               => ['PHP', 'JavaScript', 'Markdown'],
                    'manifest_kind'           => 'composer',
                    'manifest_name'           => 'acme/alpha',
                    'manifest_description'    => 'The "alpha" tool: reads a/b\\c paths — ünïcødé ✓',
                    'first_seen_at'           => '2026-12-01 08:00:00',
                    'last_change_at'          => '2026-12-23 11:02:03',
                    'git_branch'              => 'feature/ünï-"quoted"',
                    'git_detached'            => false,
                    'git_has_upstream'        => true,
                    'git_ahead'               => 2,
                    'git_behind'              => 3,
                    'git_uncommitted'         => 4,
                    'git_uncommitted_since'   => '2026-12-23 10:00:00',
                    'git_last_commit_at'      => '2026-12-22 17:45:10',
                    'git_last_commit_subject' => 'Fix "quoted" path a/b\\c — ünïcødé ✓ \'single\' 📦',
                    'git_commits_7d'          => 5,
                    'git_commits_30d'         => 17,
                    'plain_newest_mtime'      => null,
                    'file_count'              => 1234,
                    'file_count_capped'       => false,
                    'paused'                  => false,
                    'missing'                 => false,
                    'description'             => 'A command-line tool that reads "alpha" files from a/b paths and writes ünïcødé reports.',
                    'description_at'          => '2026-12-23 12:00:01.654321',
                    'description_model'       => 'model-one',
                    'description_fingerprint' => hash('sha256', 'alpha material'),
                ],
            ],
            [
                'name'                => 'project_git_detached',
                'model'               => Project::class,
                'datetime_attributes' => $projectDates,
                'attributes'          => [
                    'id'                      => 'c0a8f2d4-6b1e-4f3a-9c2d-7e5f1a2b3c02',
                    'user_id'                 => $user,
                    'node_id'                 => self::NODE_A,
                    'location_key'            => LocationKey::for(self::NODE_A, '/srv/projects/beta'),
                    'holder_epoch'            => $epoch + 1,
                    'name'                    => 'Beta renamed',
                    'directory_name'          => 'beta',
                    'kind'                    => 'git',
                    'languages'               => [],
                    'manifest_kind'           => null,
                    'manifest_name'           => null,
                    'manifest_description'    => null,
                    'first_seen_at'           => '2026-11-30 23:59:59',
                    'last_change_at'          => '2026-12-20 06:07:08',
                    'git_branch'              => null,
                    'git_detached'            => true,
                    'git_has_upstream'        => false,
                    'git_ahead'               => null,
                    'git_behind'              => null,
                    'git_uncommitted'         => 0,
                    'git_uncommitted_since'   => null,
                    'git_last_commit_at'      => '2026-12-20 06:07:08',
                    'git_last_commit_subject' => 'initial',
                    'git_commits_7d'          => 0,
                    'git_commits_30d'         => 1,
                    'plain_newest_mtime'      => null,
                    'file_count'              => 5000,
                    'file_count_capped'       => true,
                    'paused'                  => true,
                    'missing'                 => false,
                    'description'             => null,
                    'description_at'          => null,
                    'description_model'       => null,
                    'description_fingerprint' => null,
                ],
            ],
            [
                'name'                => 'project_plain',
                'model'               => Project::class,
                'datetime_attributes' => $projectDates,
                'attributes'          => [
                    'id'                      => 'c0a8f2d4-6b1e-4f3a-9c2d-7e5f1a2b3c03',
                    'user_id'                 => $user,
                    'node_id'                 => self::NODE_B,
                    'location_key'            => LocationKey::for(self::NODE_B, '/home/ünïcødé/données'),
                    'holder_epoch'            => $epoch + 2,
                    'name'                    => 'données',
                    'directory_name'          => 'données',
                    'kind'                    => 'plain',
                    'languages'               => ['Markdown'],
                    'manifest_kind'           => 'npm',
                    'manifest_name'           => '@acme/données',
                    'manifest_description'    => 'Notes and drafts',
                    'first_seen_at'           => '2026-10-05 04:03:02',
                    'last_change_at'          => '2026-12-21 21:22:23',
                ] + $gitNulls + [
                    'plain_newest_mtime'      => '2026-12-21 21:22:23',
                    'file_count'              => 17,
                    'file_count_capped'       => false,
                    'paused'                  => false,
                    'missing'                 => true,
                    'description'             => 'Notes and drafts in Markdown.',
                    'description_at'          => '2026-12-22 03:04:05.000001',
                    'description_model'       => 'Model Two (local)',
                    'description_fingerprint' => hash('sha256', 'données material'),
                ],
            ],
            [
                'name'                => 'project_fresh',
                'model'               => Project::class,
                'datetime_attributes' => $projectDates,
                'attributes'          => [
                    'id'             => 'c0a8f2d4-6b1e-4f3a-9c2d-7e5f1a2b3c04',
                    'user_id'        => $user,
                    'node_id'        => self::NODE_A,
                    'location_key'   => LocationKey::for(self::NODE_A, '/srv/projects/gamma'),
                    'holder_epoch'   => $epoch + 3,
                    'name'           => 'gamma',
                    'directory_name' => 'gamma',
                    'kind'           => 'git',
                    'first_seen_at'  => UpgradeFixtures::CAPTURE_INSTANT,
                ],
            ],
            [
                'name'                => 'note',
                'model'               => ChangeNote::class,
                'datetime_attributes' => ['written_at', 'period_start', 'period_end'],
                'attributes'          => [
                    'id'           => NoteWriter::noteId('0f8fad5b-d9cb-469f-a165-70867728950e'),
                    'user_id'      => $user,
                    'project_id'   => 'c0a8f2d4-6b1e-4f3a-9c2d-7e5f1a2b3c01',
                    'text'         => "Reworked the \"alpha\" reader for a/b\\c paths;\n\tünïcødé ✓ 📦 ".str_repeat('é', 700),
                    'written_at'   => '2026-12-23 12:30:00',
                    'period_start' => '2026-12-23 09:15:00',
                    'period_end'   => '2026-12-23 12:29:59',
                    'model'        => 'model-one',
                    'change_kind'  => 'commits',
                ],
            ],
        ];
    }

    /** @return array{laravel: string, php: string} the framework and PHP versions a fixture was captured on */
    private static function capturedOn(): array
    {
        return ['laravel' => Application::VERSION, 'php' => PHP_VERSION];
    }

    /**
     * A model test requested the way production requests one: a stand-in
     * model server registered, saved as this node's analysis model over
     * HTTP, and a test of it requested over HTTP. Returns the row as stored,
     * before its job runs (the job is left on the queue).
     *
     * @return array<string, mixed>
     */
    private function storedModelTestRow(): array
    {
        $standIn = ModelStandIn::start();
        try {
            $server = $standIn->register('S', ['model-one']);
            $user = $this->makeUser();

            $this->actingAs($user)->putJson($this->api('/settings/analysis-model'), [
                'server_id' => (string) $server->id,
                'model'     => 'model-one',
            ])->assertStatus(200);

            $response = $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
                'server_id' => (string) $server->id,
                'model'     => 'model-one',
            ]);
            $response->assertStatus(202);

            $rows = DB::table('project_portfolio_model_tests')->get();
            $this->assertCount(1, $rows, 'premise: one model test row is stored');
            $row = (array) $rows->first();
            $this->assertSame($response->json('id'), $row['id'], 'premise: the answered id is the row\'s');
            $this->assertSame([], $standIn->requests(), 'premise: nothing reached the model before the job runs');

            return $row;
        } finally {
            $standIn->stop();
        }
    }

    /**
     * Writes one fixture file: keys sorted at every depth of each object
     * (lists keep their order), pretty printed, slashes and unicode as they
     * are, with a trailing newline.
     *
     * @param array<string, mixed> $data
     */
    private function writeFixture(string $file, array $data): void
    {
        $json = json_encode(
            self::sortKeys($data),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        $path = UpgradeFixtures::path($file);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $json."\n");
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
