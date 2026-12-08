<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Support\ConnectionSpec;
use Tests\RealDatabase\Support\IsolationGuard;

/**
 * The harness every engine test needs: the run resolves a throwaway MariaDB
 * under a name it generated itself, and the isolation guard refuses a schema
 * it did not create. (The package tables land with the package migration;
 * until then the smoke test pins the engine and the guard.)
 */
#[Group('real-db')]
class HarnessSmokeTest extends RealDatabaseTestCase
{
    #[Test]
    public function the_resolved_engine_is_mariadb_on_a_database_this_run_generated(): void
    {
        $this->assertReady();

        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        $this->assertStringContainsStringIgnoringCase('mariadb', $version, 'the real engine is MariaDB');

        $spec = $this->getSpec();
        $this->assertContains($spec->driver, ['mariadb', 'mysql']);
        $this->assertStringStartsWith('project_portfolio_realdb_', $spec->database,
            'the ephemeral database must carry the name this run generated');
    }

    #[Test]
    public function the_isolation_guard_refuses_a_schema_holding_a_foreign_table(): void
    {
        $this->assertReady();

        $spec = $this->getSpec();
        $second = 'project_portfolio_guard_probe_'.bin2hex(random_bytes(4));

        // A second throwaway database inside this run's own container.
        $root = self::pdoFor($spec, null);
        $root->exec("CREATE DATABASE `{$second}`");

        try {
            $root->exec("CREATE TABLE `{$second}`.`somebody_elses_table` (id INT PRIMARY KEY)");

            $foreign = new ConnectionSpec(
                driver: $spec->driver,
                host: $spec->host,
                port: $spec->port,
                database: $second,
                username: $spec->username,
                password: $spec->password,
                origin: 'ephemeral',
                containerId: $spec->containerId,
            );

            $verdict = (new IsolationGuard())->check($foreign, $second);

            $this->assertFalse($verdict->isolated, 'a schema with a table the harness did not create must be refused');
            $this->assertFalse($verdict->checks['schema_is_empty'] ?? true);
            $this->assertStringContainsString("{$spec->host}:{$spec->port}/{$second}", $verdict->refusalMessage);

            // The same database, emptied, is accepted: the refusal is about the table.
            $root->exec("DROP TABLE `{$second}`.`somebody_elses_table`");
            $this->assertTrue((new IsolationGuard())->check($foreign, $second)->isolated);

            // And a name mismatch is refused even on an empty schema.
            $mismatch = (new IsolationGuard())->check($foreign, 'some_other_database');
            $this->assertFalse($mismatch->isolated);
            $this->assertFalse($mismatch->checks['database_name_matches'] ?? true);
        } finally {
            $root->exec("DROP DATABASE IF EXISTS `{$second}`");
        }
    }

    #[Test]
    public function the_resolved_driver_is_the_production_engine(): void
    {
        $this->assertReady();

        $this->assertContains($this->getSpec()->driver, ['mariadb', 'mysql']);
        $this->assertContains(DB::connection()->getDriverName(), ['mariadb', 'mysql']);
    }
}
