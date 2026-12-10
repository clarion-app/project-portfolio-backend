<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The node settings migration on the production engine.
 *
 * The harness has already run llm-client's migrations and the package's,
 * on the same throwaway database. The tests read the migrated schema back
 * from INFORMATION_SCHEMA and compare it with the design's column table,
 * written out here in full; roll the migration back to the schema of the
 * git pull migration, write rows into the existing tables, run it again
 * and check those rows are unchanged and the new table is present and
 * empty; check that running it a second time changes nothing and that
 * rolling it back drops exactly the new table; and compare the migrated
 * table with the fast suite's hand-declared one.
 */
#[Group('real-db')]
class NodeSettingsMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_12_000001_add_node_settings.php';

    private const TABLE = 'project_portfolio_node_settings';

    private const UINT_NULL = [['int'], null, 'YES', true, null];
    private const STAMP_NULL = [['datetime', 'timestamp'], null, 'YES', false, null];

    /** @return array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool, 4: string|null}> every column */
    private static function columns(): array
    {
        return [
            'node_id'               => [['char', 'uuid'], null, 'NO', false, null],
            'allowed_locations'     => [['mediumtext'], null, 'YES', false, null],
            'pull_enabled'          => [['tinyint'], null, 'YES', false, 'tinyint(1)'],
            'pull_interval_minutes' => self::UINT_NULL,
            'scan_interval_minutes' => self::UINT_NULL,
            'requests_per_run'      => self::UINT_NULL,
            'requests_per_day'      => self::UINT_NULL,
            'changed_at'            => [['datetime'], null, 'YES', false, null],
            'created_at'            => self::STAMP_NULL,
            'updated_at'            => self::STAMP_NULL,
        ];
    }

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    #[Test]
    public function the_table_has_exactly_the_design_columns_and_types(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the node settings migration is part of the package');

        $this->assertTrue($this->hasTable(self::TABLE), 'the migration made '.self::TABLE);
        $this->assertColumnsInclude(self::TABLE, self::columns());
        $this->assertEqualsCanonicalizing(array_keys(self::columns()), $this->columnNames(self::TABLE), 'exactly the design columns');

        $nodeId = $this->column(self::TABLE, 'node_id');
        $this->assertContains(strtolower((string) $nodeId->COLUMN_TYPE), ['char(36)', 'uuid'], 'node_id is a uuid column');

        foreach (array_keys(self::columns()) as $column) {
            if ($column !== 'node_id') {
                $this->assertNoDefault(self::TABLE, $column);
            }
        }
    }

    #[Test]
    public function the_only_key_is_the_node_id_and_there_is_no_foreign_key(): void
    {
        $this->assertReady();
        $this->assertTrue($this->hasTable(self::TABLE), 'premise: the migration made '.self::TABLE);

        $indexes = $this->indexes(self::TABLE);
        $this->assertSame(['PRIMARY'], array_keys($indexes), 'read by primary key only: no other index');
        $this->assertSame(['node_id'], $indexes['PRIMARY']['columns']);
        $this->assertSame(0, $this->foreignKeyCount(self::TABLE));
    }

    #[Test]
    public function existing_rows_are_unchanged_and_the_new_table_starts_empty(): void
    {
        $this->assertReady();

        $migration = $this->migration();
        $projectId = (string) Str::uuid();
        try {
            $migration->down();
            $this->assertFalse($this->hasTable(self::TABLE), 'premise: the schema is back to the git pull migration');

            DB::table('project_portfolio_projects')->insert([
                'id'             => $projectId,
                'user_id'        => (string) Str::uuid(),
                'node_id'        => self::NODE_A,
                'location_key'   => (string) Str::uuid(),
                'holder_epoch'   => 1,
                'name'           => 'existing',
                'directory_name' => 'existing',
                'kind'           => 'git',
                'first_seen_at'  => '2026-12-09 10:00:00',
                'created_at'     => '2026-12-09 10:00:00',
                'updated_at'     => '2026-12-09 10:00:00',
            ]);
            DB::table('project_portfolio_locations')->insert([
                'node_id'       => self::NODE_A,
                'project_id'    => $projectId,
                'holder_epoch'  => 1,
                'path'          => '/srv/code/existing',
                'path_hash'     => hash('sha256', '/srv/code/existing'),
                'next_check_at' => '2026-12-09 10:15:00',
                'pull_enabled'  => 0,
                'created_at'    => '2026-12-09 10:00:00',
                'updated_at'    => '2026-12-09 10:00:00',
            ]);
            DB::table('project_portfolio_settings')->insert([
                'node_id'    => self::NODE_A,
                'server_id'  => (string) Str::uuid(),
                'model'      => 'existing-model',
                'changed_at' => '2026-12-09 10:00:00',
                'created_at' => '2026-12-09 10:00:00',
                'updated_at' => '2026-12-09 10:00:00',
            ]);

            $before = $this->rowsOf(['project_portfolio_projects', 'project_portfolio_locations', 'project_portfolio_settings']);
        } finally {
            $migration->up();
        }

        $this->assertTrue($this->hasTable(self::TABLE), 'the migration made '.self::TABLE);
        $this->assertSame(0, DB::table(self::TABLE)->count(), 'the new table starts empty');
        $this->assertSame($before, $this->rowsOf(['project_portfolio_projects', 'project_portfolio_locations', 'project_portfolio_settings']), 'existing rows are unchanged');
    }

    #[Test]
    public function running_the_migration_again_changes_nothing(): void
    {
        $this->assertReady();

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey(self::TABLE, $before['columns'], 'premise: the migration has run');

        DB::table(self::TABLE)->insert([
            'node_id'               => self::NODE_A,
            'scan_interval_minutes' => 30,
            'changed_at'            => '2026-12-10 10:00:00',
        ]);
        $rows = $this->rowsOf([self::TABLE]);

        $this->migration()->up();

        $this->assertSame($before, $this->schemaSnapshot(), 'a second up() changes no column, type, default or index');
        $this->assertSame($rows, $this->rowsOf([self::TABLE]), 'a second up() keeps the saved row');
    }

    #[Test]
    public function rolling_back_drops_exactly_the_new_table(): void
    {
        $this->assertReady();

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey(self::TABLE, $before['columns'], 'premise: the migration has run');

        $expected = $before;
        unset($expected['columns'][self::TABLE], $expected['indexes'][self::TABLE]);

        $migration = $this->migration();
        try {
            $migration->down();

            $this->assertSame($expected, $this->schemaSnapshot(), 'down() drops the node settings table and nothing else');
        } finally {
            // Put the schema back for the other tests.
            $migration->up();
        }

        $this->assertSame($before, $this->schemaSnapshot(), 'up() after down() restores the same schema');
    }

    #[Test]
    public function the_migrated_table_equals_the_hand_declared_one_column_for_column(): void
    {
        $this->assertReady();
        $this->assertTrue($this->hasTable(self::TABLE), 'premise: the migration made '.self::TABLE);

        $declared = $this->declaredTable(self::TABLE);
        $this->assertNotEmpty($declared, 'declarePortfolioTables() declares '.self::TABLE);

        $this->assertEqualsCanonicalizing($this->columnNames(self::TABLE), array_keys($declared), 'the same column names');

        foreach ($declared as $name => $declaredColumn) {
            $real = $this->column(self::TABLE, $name);
            $this->assertNotNull($real, "{$name} is in the migrated schema");
            $this->assertSame($declaredColumn['notnull'] ? 'NO' : 'YES', $real->IS_NULLABLE, "{$name}: nullability matches the hand-declared schema");
            $this->assertSame(
                $this->normaliseDefault($declaredColumn['dflt_value']),
                $this->normaliseDefault($real->COLUMN_DEFAULT),
                "{$name}: the default matches the hand-declared schema"
            );
        }
    }

    // --- helpers ---

    private function migration(): object
    {
        $this->assertFileExists($this->migrationFile(), 'the node settings migration is part of the package');
        $migration = require $this->migrationFile();
        $this->assertIsObject($migration, 'the migration file returns a migration');

        return $migration;
    }

    private function hasTable(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table);
    }

    /**
     * @param list<string> $tables
     * @return array<string, list<string>> every row of each table, in a fixed order
     */
    private function rowsOf(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $encoded = DB::table($table)->get()->map(static fn ($row) => json_encode((array) $row))->all();
            sort($encoded);
            $rows[$table] = $encoded;
        }

        return $rows;
    }

    /**
     * Every column (type, nullability, default) and every index of the
     * database, by table.
     *
     * @return array{columns: array<string, array<string, string>>, indexes: array<string, array<string, string>>}
     */
    private function schemaSnapshot(): array
    {
        $columns = [];
        foreach (DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS '
            .'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, COLUMN_NAME'
        ) as $row) {
            $columns[$row->TABLE_NAME][$row->COLUMN_NAME] = $row->COLUMN_TYPE.'|'.$row->IS_NULLABLE.'|'.var_export($row->COLUMN_DEFAULT, true);
        }

        $indexes = [];
        foreach (DB::select(
            'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
        ) as $row) {
            $key = $row->INDEX_NAME;
            $indexes[$row->TABLE_NAME][$key] = ($indexes[$row->TABLE_NAME][$key] ?? ((int) $row->NON_UNIQUE === 0 ? 'unique:' : 'index:'))
                .$row->COLUMN_NAME.',';
        }

        $this->assertNotEmpty($columns, 'premise: the snapshot read some columns');

        return ['columns' => $columns, 'indexes' => $indexes];
    }

    /** @return list<string> */
    private function columnNames(string $table): array
    {
        return array_map(
            fn ($row) => $row->COLUMN_NAME,
            DB::select('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table])
        );
    }

    /** @param array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool, 4: string|null}> $expected */
    private function assertColumnsInclude(string $table, array $expected): void
    {
        foreach ($expected as $name => [$types, $length, $nullable, $unsigned, $columnType]) {
            $column = $this->column($table, $name);
            $this->assertNotNull($column, "{$table}.{$name} must exist");

            $this->assertContains(strtolower((string) $column->DATA_TYPE), $types, "{$table}.{$name} data type");
            $this->assertSame($nullable, $column->IS_NULLABLE, "{$table}.{$name} nullability");
            if ($length !== null) {
                $this->assertSame($length, (int) $column->CHARACTER_MAXIMUM_LENGTH, "{$table}.{$name} length");
            }
            if ($unsigned) {
                $this->assertStringContainsString('unsigned', strtolower((string) $column->COLUMN_TYPE), "{$table}.{$name} is unsigned");
            }
            if ($columnType !== null) {
                $this->assertSame($columnType, strtolower((string) $column->COLUMN_TYPE), "{$table}.{$name} column type");
            }
        }
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }

    private function assertNoDefault(string $table, string $column): void
    {
        $row = $this->column($table, $column);
        $this->assertNotNull($row, "{$table}.{$column} must exist");
        $this->assertContains($row->COLUMN_DEFAULT, [null, 'NULL'], "{$table}.{$column} starts empty");
    }

    /** @return array<string, array{unique: bool, columns: list<string>}> */
    private function indexes(string $table): array
    {
        $indexes = [];
        foreach (DB::select(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        ) as $row) {
            $indexes[$row->INDEX_NAME]['unique'] = (int) $row->NON_UNIQUE === 0;
            $indexes[$row->INDEX_NAME]['columns'][] = $row->COLUMN_NAME;
        }

        return $indexes;
    }

    private function foreignKeyCount(string $table): int
    {
        $row = DB::selectOne(
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table]
        );

        return (int) $row->n;
    }

    /** @return array<string, array{notnull: int, dflt_value: mixed}> the hand-declared SQLite columns of a table, read from a scratch in-memory schema */
    private function declaredTable(string $table): array
    {
        $previous = config('database.default');
        config(['database.connections.declared' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        try {
            config(['database.default' => 'declared']);
            DB::purge('declared');
            $declarer = new class('declared') extends TestCase {
            };
            (new \ReflectionMethod(TestCase::class, 'declarePortfolioTables'))->invoke($declarer);

            $columns = [];
            foreach (DB::connection('declared')->select("PRAGMA table_info({$table})") as $row) {
                $columns[$row->name] = ['notnull' => (int) $row->notnull, 'dflt_value' => $row->dflt_value];
            }

            return $columns;
        } finally {
            config(['database.default' => $previous]);
            DB::purge('declared');
        }
    }

    private function normaliseDefault(mixed $default): ?string
    {
        if ($default === null) {
            return null;
        }
        $default = trim((string) $default, "'");

        return match (strtolower($default)) {
            '0', 'false' => '0',
            '1', 'true'  => '1',
            'null'       => null,
            default      => $default,
        };
    }
}
