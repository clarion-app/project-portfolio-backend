<?php

namespace Tests\Fixtures\upgrade;

use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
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

    /** legacy-ids.json: the ids this line's generators give. */
    #[Test]
    public function legacy_ids(): void
    {
        $this->markTestIncomplete('legacy-ids.json is not captured yet.');
    }

    /** package-ids.json: the name-based ids this package derives. */
    #[Test]
    public function package_ids(): void
    {
        $this->markTestIncomplete('package-ids.json is not captured yet.');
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
