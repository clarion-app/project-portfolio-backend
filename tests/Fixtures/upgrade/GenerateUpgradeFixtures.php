<?php

namespace Tests\Fixtures\upgrade;

use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use ClarionApp\ProjectPortfolio\Notes\NoteWriter;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UuidShape;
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

    /** replicated-payloads.json: what the bridged models publish. */
    #[Test]
    public function replicated_payloads(): void
    {
        $this->markTestIncomplete('replicated-payloads.json is not captured yet.');
    }

    /** saved-state.json: rows as this line stores them. */
    #[Test]
    public function saved_state(): void
    {
        $this->markTestIncomplete('saved-state.json is not captured yet.');
    }

    /** responses.json: what the GET routes answer. */
    #[Test]
    public function responses(): void
    {
        $this->markTestIncomplete('responses.json is not captured yet.');
    }

    /** operations.json: the assistant operation list. */
    #[Test]
    public function operations(): void
    {
        $this->markTestIncomplete('operations.json is not captured yet.');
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
