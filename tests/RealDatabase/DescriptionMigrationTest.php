<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The description migration on the production engine.
 *
 * The harness has already run llm-client's migrations and the package's,
 * on the same throwaway database. The tests read the migrated schema back
 * from INFORMATION_SCHEMA and compare it with the design's column tables,
 * written out here in full; check that running the migration again
 * changes nothing and that rolling it back removes exactly what it added;
 * and compare the migrated schema with the fast suite's hand-declared one.
 */
#[Group('real-db')]
class DescriptionMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_09_000001_add_project_descriptions.php';

    private const NEW_TABLES = [
        'project_portfolio_settings',
        'project_portfolio_describe_lanes',
        'project_portfolio_description_requests',
        'project_portfolio_model_tests',
    ];

    private const UUID = [['char'], 36, 'NO', false, null];
    private const UUID_NULL = [['char'], 36, 'YES', false, null];
    private const CHAR36 = [['char'], 36, 'NO', false, null];
    private const CHAR36_NULL = [['char'], 36, 'YES', false, null];
    private const CHAR64_NULL = [['char'], 64, 'YES', false, null];
    private const DT = [['datetime'], null, 'NO', false, null];
    private const DT_NULL = [['datetime'], null, 'YES', false, null];
    private const STAMP_NULL = [['datetime', 'timestamp'], null, 'YES', false, null];
    private const UINT_DEFAULT_ZERO = [['int'], null, 'NO', true, null];

    /** @return array<string, array> the four bridged columns added to the project record */
    private static function newProjectColumns(): array
    {
        return [
            'description'             => [['varchar'], 1000, 'YES', false, null],
            'description_at'          => self::DT_NULL,
            'description_model'       => [['varchar'], 255, 'YES', false, null],
            'description_fingerprint' => self::CHAR64_NULL,
        ];
    }

    /** @return array<string, array> the five per-node columns added to the location */
    private static function newLocationColumns(): array
    {
        return [
            'material_fingerprint'  => self::CHAR64_NULL,
            'describe_attempt_id'   => self::CHAR36_NULL,
            'describe_attempted_at' => self::DT_NULL,
            'describe_failed_at'    => self::DT_NULL,
            'describe_reason'       => [['varchar'], 255, 'YES', false, null],
        ];
    }

    /** @return array<string, array<string, array>> each new table, every column */
    private static function newTableColumns(): array
    {
        return [
            'project_portfolio_settings' => [
                'node_id'    => self::UUID,
                'server_id'  => self::UUID_NULL,
                'model'      => [['varchar'], 255, 'YES', false, null],
                'changed_at' => self::DT_NULL,
                'created_at' => self::STAMP_NULL,
                'updated_at' => self::STAMP_NULL,
            ],
            'project_portfolio_describe_lanes' => [
                'node_id'            => self::UUID,
                'run_id'             => self::UUID_NULL,
                'run_started_at'     => self::DT_NULL,
                'run_budget'         => self::UINT_DEFAULT_ZERO,
                'run_sent'           => self::UINT_DEFAULT_ZERO,
                'run_skip_users'     => [['text'], null, 'YES', false, null],
                'run_ended_at'       => self::DT_NULL,
                'run_end_reason'     => [['varchar'], 32, 'YES', false, null],
                'backoff_until'      => self::DT_NULL,
                'queued_token'       => self::CHAR36_NULL,
                'queued_at'          => self::DT_NULL,
                'attempt_id'         => self::CHAR36_NULL,
                'attempt_project_id' => self::UUID_NULL,
                'attempt_started_at' => self::DT_NULL,
                'attempt_until'      => self::DT_NULL,
                'attempt_work'       => [['varchar'], 16, 'YES', false, null],
                'created_at'         => self::STAMP_NULL,
                'updated_at'         => self::STAMP_NULL,
            ],
            'project_portfolio_description_requests' => [
                'id'         => self::UUID,
                'node_id'    => self::UUID,
                'attempt_id' => self::CHAR36,
                'project_id' => self::UUID,
                'user_id'    => self::UUID,
                'counted_at' => self::DT,
                'work'       => [['varchar'], 16, 'NO', false, null],
                'created_at' => self::STAMP_NULL,
            ],
            'project_portfolio_model_tests' => [
                'id'          => self::UUID,
                'node_id'     => self::UUID,
                'user_id'     => self::UUID,
                'server_id'   => self::UUID,
                'model'       => [['varchar'], 255, 'NO', false, null],
                'state'       => [['varchar'], 16, 'NO', false, null],
                'token'       => self::CHAR36_NULL,
                'queued_at'   => self::DT_NULL,
                'started_at'  => self::DT_NULL,
                'finished_at' => self::DT_NULL,
                'reason'      => [['varchar'], 255, 'YES', false, null],
                'created_at'  => self::STAMP_NULL,
                'updated_at'  => self::STAMP_NULL,
            ],
        ];
    }

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    #[Test]
    public function llm_client_and_both_package_migrations_ran_on_the_same_database(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the description migration is part of the package');

        $migrations = DB::table('migrations')->pluck('migration')->all();
        $this->assertContains('2026_12_08_000000_add_source_to_usage_records_table', $migrations, "llm-client's migrations ran here");
        $this->assertContains('2026_12_08_000001_create_project_portfolio_tables', $migrations, "the package's first migration ran here");
        $this->assertContains('2026_12_09_000001_add_project_descriptions', $migrations, 'the description migration ran here');

        $this->assertNotNull($this->column('usage_records', 'source'), "llm-client's usage_records.source exists on this database");
    }

    #[Test]
    public function the_record_and_the_location_gain_exactly_the_description_columns(): void
    {
        $this->assertReady();

        $this->assertColumnsInclude('project_portfolio_projects', self::newProjectColumns());
        $this->assertColumnsInclude('project_portfolio_locations', self::newLocationColumns());

        foreach (array_keys(self::newProjectColumns()) as $column) {
            $this->assertNoDefault('project_portfolio_projects', $column);
        }
        foreach (array_keys(self::newLocationColumns()) as $column) {
            $this->assertNoDefault('project_portfolio_locations', $column);
        }
    }

    #[Test]
    public function the_four_new_tables_have_exactly_the_design_columns(): void
    {
        $this->assertReady();

        foreach (self::newTableColumns() as $table => $columns) {
            $this->assertTrue($this->hasTable($table), "{$table} must exist");
            $this->assertColumnsInclude($table, $columns);
            $this->assertEqualsCanonicalizing(array_keys($columns), $this->columnNames($table), "{$table} has exactly the design columns");
        }

        $this->assertSame('0', $this->defaultOf('project_portfolio_describe_lanes', 'run_budget'), 'run_budget defaults to 0');
        $this->assertSame('0', $this->defaultOf('project_portfolio_describe_lanes', 'run_sent'), 'run_sent defaults to 0');
        foreach (['backoff_until', 'run_skip_users', 'run_end_reason', 'queued_token', 'attempt_id', 'attempt_until'] as $column) {
            $this->assertNoDefault('project_portfolio_describe_lanes', $column);
        }
    }

    #[Test]
    public function the_keys_and_indexes_are_the_design_ones(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasPrimaryKey('project_portfolio_settings', ['node_id']), 'settings: primary key node_id');
        $this->assertTrue($this->hasPrimaryKey('project_portfolio_describe_lanes', ['node_id']), 'lanes: primary key node_id');
        $this->assertTrue($this->hasPrimaryKey('project_portfolio_description_requests', ['id']), 'requests: primary key id');
        $this->assertTrue($this->hasPrimaryKey('project_portfolio_model_tests', ['id']), 'model tests: primary key id');

        $this->assertTrue($this->hasIndex('project_portfolio_description_requests', ['attempt_id'], unique: true), 'requests: attempt_id unique');
        $this->assertTrue($this->hasIndex('project_portfolio_description_requests', ['node_id', 'counted_at'], unique: false), 'requests: index (node_id, counted_at)');
        $this->assertTrue($this->hasIndex('project_portfolio_model_tests', ['node_id', 'user_id'], unique: true), 'model tests: unique (node_id, user_id)');

        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, $this->foreignKeyCount($table), "{$table}: no foreign key (llm-client's servers are bridged and soft-delete)");
        }
    }

    #[Test]
    public function running_the_migration_again_changes_nothing(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey('project_portfolio_settings', $before['columns'], 'premise: the migration has run');

        $this->migration()->up();

        $this->assertSame($before, $this->schemaSnapshot(), 'a second up() changes no column, type, default or index');
    }

    #[Test]
    public function rolling_back_removes_exactly_the_additions(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey('project_portfolio_settings', $before['columns'], 'premise: the migration has run');

        $expected = $before;
        foreach (self::NEW_TABLES as $table) {
            unset($expected['columns'][$table], $expected['indexes'][$table]);
        }
        foreach (array_keys(self::newProjectColumns()) as $column) {
            unset($expected['columns']['project_portfolio_projects'][$column]);
        }
        foreach (array_keys(self::newLocationColumns()) as $column) {
            unset($expected['columns']['project_portfolio_locations'][$column]);
        }

        $migration = $this->migration();
        try {
            $migration->down();

            $this->assertSame($expected, $this->schemaSnapshot(), 'down() drops the four tables and the nine columns, and nothing else');
        } finally {
            // Put the schema back for the other tests of this class: this
            // migration, then every later one (they add columns to the
            // tables this one creates).
            $migration->up();
            foreach ($this->laterMigrations() as $later) {
                $later->up();
            }
        }

        $this->assertSame($before, $this->schemaSnapshot(), 'up() after down() restores the same schema');
    }

    #[Test]
    public function the_migrated_schema_equals_the_hand_declared_schema_column_for_column(): void
    {
        $this->assertReady();

        $tables = array_merge(['project_portfolio_projects', 'project_portfolio_locations'], self::NEW_TABLES);

        foreach ($tables as $table) {
            $this->assertTrue($this->hasTable($table), "premise: the migration made {$table}");

            $declared = $this->declaredTable($table);
            $this->assertNotEmpty($declared, "declarePortfolioTables() declares {$table}");

            $this->assertEqualsCanonicalizing($this->columnNames($table), array_keys($declared), "{$table}: the same column names");

            foreach ($declared as $name => $declaredColumn) {
                $real = $this->column($table, $name);
                $this->assertNotNull($real, "{$table}.{$name} is in the migrated schema");
                $this->assertSame(
                    $declaredColumn['notnull'] ? 'NO' : 'YES',
                    $real->IS_NULLABLE,
                    "{$table}.{$name}: nullability matches the hand-declared schema"
                );
                $this->assertSame(
                    $this->normaliseDefault($declaredColumn['dflt_value']),
                    $this->normaliseDefault($real->COLUMN_DEFAULT),
                    "{$table}.{$name}: the default matches the hand-declared schema"
                );
            }
        }
    }

    // --- helpers ---

    private function migration(): object
    {
        $migration = require $this->migrationFile();
        $this->assertIsObject($migration, 'the migration file returns a migration');

        return $migration;
    }

    /** @return list<object> the package's migrations after this one, in order */
    private function laterMigrations(): array
    {
        $later = [];
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $file) {
            if (strcmp(basename($file), basename(self::MIGRATION)) > 0) {
                $later[basename($file)] = $file;
            }
        }
        ksort($later);

        return array_values(array_map(static fn (string $file): object => require $file, $later));
    }

    private function hasTable(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table);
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
        $this->assertTrue($this->hasTable($table), "{$table} must exist");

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

    private function defaultOf(string $table, string $column): ?string
    {
        $row = $this->column($table, $column);
        $this->assertNotNull($row, "{$table}.{$column} must exist");

        return $row->COLUMN_DEFAULT === null ? null : trim((string) $row->COLUMN_DEFAULT, "'");
    }

    private function assertNoDefault(string $table, string $column): void
    {
        $row = $this->column($table, $column);
        $this->assertNotNull($row, "{$table}.{$column} must exist");
        $this->assertContains($row->COLUMN_DEFAULT, [null, 'NULL'], "{$table}.{$column} starts empty");
    }

    /** @return array<string, array{unique: bool, primary: bool, columns: list<string>}> */
    private function indexes(string $table): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->INDEX_NAME]['unique'] = (int) $row->NON_UNIQUE === 0;
            $indexes[$row->INDEX_NAME]['primary'] = $row->INDEX_NAME === 'PRIMARY';
            $indexes[$row->INDEX_NAME]['columns'][] = $row->COLUMN_NAME;
        }

        return $indexes;
    }

    /** @param list<string> $columns in index order */
    private function hasIndex(string $table, array $columns, bool $unique): bool
    {
        foreach ($this->indexes($table) as $index) {
            if ($index['columns'] === $columns && $index['unique'] === $unique) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $columns in key order */
    private function hasPrimaryKey(string $table, array $columns): bool
    {
        foreach ($this->indexes($table) as $index) {
            if ($index['primary'] && $index['columns'] === $columns) {
                return true;
            }
        }

        return false;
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
