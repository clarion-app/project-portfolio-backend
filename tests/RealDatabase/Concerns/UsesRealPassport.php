<?php

namespace Tests\RealDatabase\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;

/**
 * Passport as an installed node runs it, on the harness's throwaway MariaDB.
 *
 * - The schema is clarion-app/backend's own Passport migrations
 *   (`vendor/clarion-app/backend/src/PassportMigrations`), the files the
 *   installer copies into a node's `database/migrations` and migrates:
 *   UUID user and client ids, a 100-character token id. Passport's own
 *   migrations are not used; they are not the schema a node has. They run
 *   once per class, on the database the base class verified empty before
 *   its first migration, and nowhere else.
 * - The keys are made by `passport:keys` into a temporary directory set as
 *   Passport's key path, and the personal access client by
 *   `passport:client --personal`, the two steps the installer runs. On this
 *   schema the client is one `oauth_clients` row; Passport 13 writes nothing
 *   to `oauth_personal_access_clients`.
 * - The `api` guard uses the `passport` driver, configured as
 *   ClarionBackendServiceProvider configures it on a node.
 *
 * For a RealDatabaseTestCase: list PassportServiceProvider among the
 * providers (passportProvider()), call usePassportGuard() from
 * getEnvironmentSetUp(), setUpPassport() from setUp() after the parent and
 * tearDownPassport() from tearDown() before the parent. The `oauth_*`
 * tables are truncated before each test (they are among $seedTables through
 * passportTables()) and again at teardown, and the keys are deleted.
 */
trait UsesRealPassport
{
    /** The node's Passport tables, as backend's migrations create them. */
    protected static function passportTables(): array
    {
        return [
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_refresh_tokens',
            'oauth_clients',
            'oauth_personal_access_clients',
        ];
    }

    private ?string $passportKeyDir = null;

    private ?string $passportKeyPathBefore = null;

    protected static function passportProvider(): string
    {
        return PassportServiceProvider::class;
    }

    /** The `api` guard as ClarionBackendServiceProvider sets it on a node. */
    protected function usePassportGuard($app): void
    {
        $app['config']->set('auth.guards.api', [
            'driver'   => 'passport',
            'provider' => 'users',
            'hash'     => false,
        ]);
    }

    protected function setUpPassport(): void
    {
        if ($this->skippedClass) {
            return;
        }
        $this->assertReady();

        if (!Schema::hasTable('oauth_access_tokens')) {
            $path = dirname((new \ReflectionClass(\ClarionApp\Backend\ApiManager::class))->getFileName()).'/PassportMigrations';
            $this->assertDirectoryExists($path, "backend's Passport migrations are installed");

            $exit = Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]);
            $this->assertSame(0, $exit, "backend's Passport migrations ran: ".Artisan::output());
        }
        $this->assertNodePassportSchema();

        $this->passportKeyPathBefore = Passport::$keyPath;
        $this->passportKeyDir = sys_get_temp_dir().'/portfolio-passport-keys-'.bin2hex(random_bytes(6));
        mkdir($this->passportKeyDir, 0700, true);
        Passport::loadKeysFrom($this->passportKeyDir);

        $this->assertSame(0, Artisan::call('passport:keys', ['--force' => true]), 'passport:keys made the keys: '.Artisan::output());
        $this->assertFileExists($this->passportKeyDir.'/oauth-private.key');
        $this->assertFileExists($this->passportKeyDir.'/oauth-public.key');

        $this->assertSame(0, Artisan::call('passport:client', ['--personal' => true, '--no-interaction' => true]), 'passport:client --personal ran: '.Artisan::output());
        $clients = DB::table('oauth_clients')->where('personal_access_client', true)->where('revoked', false)->get();
        $this->assertCount(1, $clients, 'the personal access client is one oauth_clients row, as on a node');
    }

    protected function tearDownPassport(): void
    {
        try {
            if (!$this->skippedClass && Schema::hasTable('oauth_access_tokens')) {
                DB::statement('SET FOREIGN_KEY_CHECKS = 0');
                foreach (self::passportTables() as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->truncate();
                    }
                }
                DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            }
        } finally {
            if ($this->passportKeyDir !== null) {
                foreach (glob($this->passportKeyDir.'/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($this->passportKeyDir);
                $this->passportKeyDir = null;
            }
            Passport::$keyPath = $this->passportKeyPathBefore;
            $this->passportKeyPathBefore = null;
        }
    }

    /** The key directory of this test (null once torn down). */
    protected function passportKeyDir(): ?string
    {
        return $this->passportKeyDir;
    }

    /**
     * The token table is the node's: a 100-character string id and a user id
     * that holds a UUID. Another migration set (Passport's own makes
     * `user_id` an unsigned integer) fails here.
     */
    private function assertNodePassportSchema(): void
    {
        $columns = [];
        foreach (DB::select(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['oauth_access_tokens']
        ) as $column) {
            $columns[$column->name] = strtolower((string) $column->type);
        }

        $this->assertSame('varchar(100)', $columns['id'] ?? null, 'oauth_access_tokens.id is the node\'s varchar(100)');
        $this->assertContains($columns['user_id'] ?? null, ['uuid', 'char(36)'], 'oauth_access_tokens.user_id holds a UUID, as on a node');
        $this->assertContains($columns['client_id'] ?? null, ['uuid', 'char(36)'], 'oauth_access_tokens.client_id holds a UUID, as on a node');
        $this->assertArrayHasKey('name', $columns, 'oauth_access_tokens has the name column the refusal reads');
        $this->assertTrue(Schema::hasTable('oauth_personal_access_clients'), 'the node\'s schema has oauth_personal_access_clients');
        $this->assertTrue(Schema::hasColumn('oauth_clients', 'personal_access_client'), 'the node\'s oauth_clients has personal_access_client');
        $this->assertFalse(Schema::hasColumn('oauth_clients', 'grant_types'), 'the node\'s oauth_clients has no grant_types column');
    }
}
