<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as BaseTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Before;
use Tests\RealDatabase\Support\ConnectionSpec;
use Tests\RealDatabase\Support\DatabaseProvisioner;
use Tests\RealDatabase\Support\IsolationGuard;
use Tests\RealDatabase\Support\IsolationVerdict;
use Tests\RealDatabase\Support\ProvisionOutcome;

/**
 * Base class for the real-engine (`real-db`) tests.
 *
 * - The database comes from DatabaseProvisioner: a throwaway mariadb:11.8
 *   container this run starts and destroys (or, for CI only, an explicitly
 *   supplied empty database behind PROJECT_PORTFOLIO_REAL_DB_ALLOW_SUPPLIED=1).
 * - Before the first migration, IsolationGuard verifies the driver is
 *   mariadb/mysql, the database name equals the one this run generated (or
 *   was explicitly given), and the schema is empty; otherwise every test in
 *   the class fails, naming host, port and database. There is no bypass.
 * - The migrations run once per class: llm-client's (its provider is
 *   registered, so this package can reach llm-client's real one-shot model
 *   path) and the package's own, both on the same verified database. The
 *   package tables and the llm-client tables the tests write are truncated
 *   before each test.
 * - With no Docker the tests skip, unless PROJECT_PORTFOLIO_REAL_DB_STRICT=1,
 *   which turns the skip into a failure.
 */
abstract class RealDatabaseTestCase extends BaseTestCase
{
    /** The package tables, truncated before each test. */
    public const PORTFOLIO_TABLES = [
        'project_portfolio_projects',
        'project_portfolio_locations',
        'project_portfolio_settings',
        'project_portfolio_describe_lanes',
        'project_portfolio_description_requests',
        'project_portfolio_model_tests',
        'project_portfolio_change_notes',
        'project_portfolio_note_listings',
        'project_portfolio_node_settings',
    ];

    /**
     * The llm-client tables a one-shot model request reads or writes (the
     * same set the fast suite declares by hand), truncated before each test.
     */
    public const LLM_CLIENT_TABLES = [
        'llm_servers',
        'language_models',
        'llm_role_assignments',
        'spending_ceilings',
        'agent_runs',
        'model_prices',
        'usage_records',
        'agent_run_steps',
        'usage_summaries',
        'agent_run_actions',
        'agent_run_status_messages',
        'cost_reservations',
        'cost_summaries',
        'task_budgets',
        'agent_run_resume_events',
        'agent_questions',
    ];

    /** The two simulated nodes (mirrors the fast-suite base). */
    public const NODE_A = '11111111-1111-4111-8111-111111111111';
    public const NODE_B = '22222222-2222-4222-8222-222222222222';

    protected ?DatabaseProvisioner $provisioner = null;
    protected ?ProvisionOutcome $outcome = null;
    protected ?ConnectionSpec $spec = null;
    protected ?IsolationVerdict $verdict = null;
    protected bool $migrated = false;
    protected bool $skippedClass = false;

    /** Extra tables a subclass seeds, truncated before each test as well. */
    protected array $seedTables = [];

    private static ?string $stateOwner = null;
    private static ?DatabaseProvisioner $sharedProvisioner = null;
    private static ?ProvisionOutcome $sharedOutcome = null;
    private static ?ConnectionSpec $sharedSpec = null;
    private static ?IsolationVerdict $sharedVerdict = null;
    private static bool $sharedMigrated = false;

    /** A class-level failure every test in the class reports (config error, isolation refusal, migration failure). */
    private static ?string $sharedFailure = null;

    protected function getPackageProviders($app): array
    {
        return [LlmClientServiceProvider::class, ProjectPortfolioServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        if ($this->spec !== null) {
            $app['config']->set('database.default', 'mysql');
            $app['config']->set('database.connections.mysql', $this->spec->toConnectionConfig());
        }

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        // This node's identity; a fixed node A by default.
        $app['config']->set('clarion.node_id', self::NODE_A);

        $app['config']->set('eloquent-multichain-bridge.disabled', true);

        $app['config']->set('auth.defaults.guard', 'api');
        $app['config']->set('auth.guards.api', [
            'driver'   => 'session',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model'  => \ClarionApp\Backend\Models\User::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        $app->singleton('multichain', function () {
            return new class {
                public function __call($method, $arguments) { return null; }
                public function publish($stream, $key, $value) { return 'stub-txid'; }
                public function liststreams($stream) { throw new \Exception('not found'); }
                public function create($type, $name, $private) { return null; }
                public function subscribe($stream) { return null; }
            };
        });
    }

    #[Before]
    protected function provisionDatabase(): void
    {
        if (self::$stateOwner !== static::class) {
            self::resetClassState();
            self::$stateOwner = static::class;
            self::acquireDatabase();
        }

        $this->provisioner = self::$sharedProvisioner;
        $this->outcome     = self::$sharedOutcome;
        $this->spec        = self::$sharedSpec;
        $this->verdict     = self::$sharedVerdict;
        $this->migrated    = self::$sharedMigrated;

        if (self::$sharedFailure !== null) {
            $this->skippedClass = true;
            $this->fail(self::$sharedFailure);
        }

        if ($this->outcome === null || !$this->outcome->isAvailable()) {
            $this->handleUnavailable();
        }
    }

    /** Obtain and verify a database for the current class (static state only). */
    private static function acquireDatabase(): void
    {
        self::$sharedProvisioner = new DatabaseProvisioner();
        self::$sharedProvisioner->registerShutdownHandler();

        try {
            self::$sharedOutcome = self::$sharedProvisioner->provision();
        } catch (\RuntimeException $e) {
            self::$sharedFailure = 'Real-database configuration error: '.$e->getMessage();

            return;
        }

        if (!self::$sharedOutcome->isAvailable()) {
            return;
        }

        self::$sharedSpec = self::$sharedOutcome->spec();

        // Verified before anything writes to the instance.
        self::$sharedVerdict = (new IsolationGuard())->check(
            self::$sharedSpec,
            self::$sharedProvisioner->expectedDatabaseName()
        );

        if (!self::$sharedVerdict->isolated) {
            self::$sharedFailure = 'Isolation guard refused: '.self::$sharedVerdict->refusalMessage;

            return;
        }

        if (self::$sharedSpec->origin === 'supplied') {
            $spec = self::$sharedSpec;
            register_shutdown_function(static fn () => self::dropAllTables($spec));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->spec !== null && !$this->skippedClass) {
            $this->app['config']->set('database.default', 'mysql');
            $this->app['config']->set('database.connections.mysql', $this->spec->toConnectionConfig());
        }

        if (!$this->skippedClass && !self::$sharedMigrated) {
            $this->runMigrations();
        }
        $this->migrated = self::$sharedMigrated;

        if (!$this->skippedClass && $this->migrated) {
            $this->truncateTables();
        }
    }

    public static function tearDownAfterClass(): void
    {
        $spec = self::$sharedSpec;

        if ($spec !== null && $spec->origin === 'supplied' && self::$sharedVerdict?->isolated) {
            self::dropAllTables($spec);
        }

        self::$sharedProvisioner?->teardown();
        self::resetClassState();

        parent::tearDownAfterClass();
    }

    private static function resetClassState(): void
    {
        self::$stateOwner        = null;
        self::$sharedProvisioner = null;
        self::$sharedOutcome     = null;
        self::$sharedSpec        = null;
        self::$sharedVerdict     = null;
        self::$sharedMigrated    = false;
        self::$sharedFailure     = null;
    }

    /** Safe only because the guard proved the schema was empty before the first migration. */
    private static function dropAllTables(ConnectionSpec $spec): void
    {
        try {
            $pdo = self::pdoFor($spec, $spec->database);
            $tables = $pdo->query(
                'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES '
                ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
            )->fetchAll(PDO::FETCH_COLUMN);

            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                $pdo->exec('DROP TABLE IF EXISTS `'.str_replace('`', '', (string) $table).'`');
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (PDOException) {
            // Best effort: the next class's isolation guard reports leftovers.
        }
    }

    /** llm-client's and the package's migrations, against the verified instance only. */
    private function runMigrations(): void
    {
        $exitCode = Artisan::call('migrate', ['--force' => true]);

        if ($exitCode !== 0) {
            $this->skippedClass = true;
            self::$sharedFailure = 'Migration failed: '.Artisan::output();
            $this->fail(self::$sharedFailure);
        }

        self::$sharedMigrated = true;
        $this->migrated = true;
    }

    private function truncateTables(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (array_unique(array_merge(self::PORTFOLIO_TABLES, self::LLM_CLIENT_TABLES, $this->seedTables)) as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                DB::table($table)->truncate();
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** Before any scenario body: the engine is MariaDB/MySQL and migrated, never a fallback. */
    protected function assertReady(): void
    {
        if ($this->skippedClass) {
            return;
        }

        if ($this->spec === null) {
            $this->markTestSkipped('Database not provisioned (inconclusive)');
        }

        if (!in_array($this->spec->driver, ['mariadb', 'mysql'], true)) {
            $this->fail("Inconclusive: resolved driver is '{$this->spec->driver}', expected MariaDB.");
        }

        if (!$this->migrated) {
            $this->fail('Inconclusive: migrations did not run successfully.');
        }
    }

    private function handleUnavailable(): void
    {
        $this->skippedClass = true;
        $reason = $this->outcome ? $this->outcome->diagnostic() : 'Database unavailable';

        $strict = getenv('PROJECT_PORTFOLIO_REAL_DB_STRICT');
        if ($strict === '1' || $strict === 'true') {
            $this->fail("Strict mode: {$reason}");
        }

        $this->markTestSkipped($reason);
    }

    protected function getSpec(): ?ConnectionSpec
    {
        return $this->spec;
    }

    /** A root-level PDO on the provisioned server, optionally on another database. */
    protected static function pdoFor(ConnectionSpec $spec, ?string $database): PDO
    {
        $dsn = "mysql:host={$spec->host};port={$spec->port}".($database !== null ? ";dbname={$database}" : '');

        return new PDO($dsn, $spec->username, $spec->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
