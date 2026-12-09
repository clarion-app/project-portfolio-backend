<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The change-note migration on the production engine.
 *
 * The harness has already run llm-client's migrations and the package's,
 * on the same throwaway database. The tests read the migrated schema back
 * from INFORMATION_SCHEMA and compare it with the design's column tables,
 * written out here in full; check that a ledger row written before the
 * migration reads `work = description` afterwards; that running the
 * migration again changes nothing and rolling it back removes exactly what
 * it added; and compare the migrated schema with the fast suite's
 * hand-declared one.
 */
#[Group('real-db')]
class ChangeNoteMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_10_000001_add_change_notes.php';

    private const NEW_TABLES = [
        'project_portfolio_change_notes',
        'project_portfolio_note_listings',
    ];

    private const UUID = [['char'], 36, 'NO', false, null];
    private const CHAR36_NULL = [['char'], 36, 'YES', false, null];
    private const CHAR64 = [['char'], 64, 'NO', false, null];
    private const CHAR64_NULL = [['char'], 64, 'YES', false, null];
    private const DT = [['datetime'], null, 'NO', false, null];
    private const DT_NULL = [['datetime'], null, 'YES', false, null];
    private const STAMP_NULL = [['datetime', 'timestamp'], null, 'YES', false, null];
    private const BOOL_DEFAULT_FALSE = [['tinyint'], null, 'NO', false, 'tinyint(1)'];

    /** @return array<string, array<string, array>> each new table, every column */
    private static function newTableColumns(): array
    {
        return [
            'project_portfolio_change_notes' => [
                'id'           => self::UUID,
                'user_id'      => self::UUID,
                'project_id'   => self::UUID,
                'text'         => [['varchar'], 600, 'NO', false, null],
                'written_at'   => self::DT,
                'period_start' => self::DT,
                'period_end'   => self::DT,
                'model'        => [['varchar'], 255, 'NO', false, null],
                'change_kind'  => [['varchar'], 24, 'NO', false, null],
                'created_at'   => self::STAMP_NULL,
                'updated_at'   => self::STAMP_NULL,
                'deleted_at'   => self::STAMP_NULL,
            ],
            'project_portfolio_note_listings' => [
                'node_id'     => self::UUID,
                'project_id'  => self::UUID,
                'fingerprint' => self::CHAR64,
                'entries'     => [['mediumtext'], null, 'NO', false, null],
                'entry_count' => [['int'], null, 'NO', true, null],
                'capped'      => self::BOOL_DEFAULT_FALSE,
                'created_at'  => self::STAMP_NULL,
                'updated_at'  => self::STAMP_NULL,
            ],
        ];
    }

    /** @return array<string, array> the fourteen per-node columns added to the location */
    private static function newLocationColumns(): array
    {
        return [
            'note_base_kind'              => [['varchar'], 8, 'YES', false, null],
            'note_base_fingerprint'       => self::CHAR64_NULL,
            'note_base_head_oid'          => [['varchar'], 64, 'YES', false, null],
            'note_base_branch'            => [['varchar'], 255, 'YES', false, null],
            'note_base_detached'          => self::BOOL_DEFAULT_FALSE,
            'note_base_uncommitted_count' => [['int'], null, 'YES', true, null],
            'note_base_at'                => self::DT_NULL,
            'note_seen_fingerprint'       => self::CHAR64_NULL,
            'note_owed_since'             => self::DT_NULL,
            'note_hour_from'              => self::DT_NULL,
            'note_attempt_id'             => self::CHAR36_NULL,
            'note_attempted_at'           => self::DT_NULL,
            'note_failed_at'              => self::DT_NULL,
            'note_reason'                 => [['varchar'], 255, 'YES', false, null],
        ];
    }

    /** @return array<string, array> the lane's new column */
    private static function newLaneColumns(): array
    {
        return ['attempt_work' => [['varchar'], 16, 'YES', false, null]];
    }

    /** @return array<string, array> the ledger's new column */
    private static function newLedgerColumns(): array
    {
        return ['work' => [['varchar'], 16, 'NO', false, null]];
    }

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    #[Test]
    public function the_two_new_tables_have_exactly_the_design_columns(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the change-note migration is part of the package');

        foreach (self::newTableColumns() as $table => $columns) {
            $this->assertColumnsInclude($table, $columns);
            $this->assertEqualsCanonicalizing(array_keys($columns), $this->columnNames($table), "{$table} has exactly the design columns");
        }

        $this->assertSame('0', $this->defaultOf('project_portfolio_note_listings', 'capped'), 'capped defaults to false');
        foreach (['text', 'model', 'change_kind', 'written_at', 'period_start', 'period_end', 'deleted_at'] as $column) {
            $this->assertNoDefault('project_portfolio_change_notes', $column);
        }
    }

    #[Test]
    public function the_location_lane_and_ledger_gain_exactly_the_note_columns(): void
    {
        $this->assertReady();

        $this->assertColumnsInclude('project_portfolio_locations', self::newLocationColumns());
        $this->assertColumnsInclude('project_portfolio_describe_lanes', self::newLaneColumns());
        $this->assertColumnsInclude('project_portfolio_description_requests', self::newLedgerColumns());

        $this->assertSame('0', $this->defaultOf('project_portfolio_locations', 'note_base_detached'), 'note_base_detached defaults to false');
        foreach (array_keys(self::newLocationColumns()) as $column) {
            if ($column !== 'note_base_detached') {
                $this->assertNoDefault('project_portfolio_locations', $column);
            }
        }
        $this->assertNoDefault('project_portfolio_describe_lanes', 'attempt_work');
        $this->assertSame('description', $this->defaultOf('project_portfolio_description_requests', 'work'), 'work defaults to description');
    }

    #[Test]
    public function the_keys_and_indexes_are_the_design_ones(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasPrimaryKey('project_portfolio_change_notes', ['id']), 'change notes: primary key id');
        $this->assertTrue($this->hasIndex('project_portfolio_change_notes', ['project_id', 'written_at'], unique: false), 'change notes: index (project_id, written_at)');
        $this->assertTrue($this->hasIndex('project_portfolio_change_notes', ['user_id'], unique: false), 'change notes: index user_id');
        $this->assertTrue($this->hasPrimaryKey('project_portfolio_note_listings', ['node_id', 'project_id']), 'listings: primary key (node_id, project_id)');

        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, $this->foreignKeyCount($table), "{$table}: no foreign key (bridged rows arrive and leave by replication)");
        }
    }

    #[Test]
    public function a_ledger_row_written_before_the_migration_reads_work_description(): void
    {
        $this->assertReady();
        $this->assertNotNull($this->column('project_portfolio_description_requests', 'work'), 'premise: the migration added work');

        $migration = $this->migration();
        $id = (string) Str::uuid();
        try {
            $migration->down();
            $this->assertNull($this->column('project_portfolio_description_requests', 'work'), 'premise: the ledger is back to its earlier shape');

            DB::table('project_portfolio_description_requests')->insert([
                'id'         => $id,
                'node_id'    => self::NODE_A,
                'attempt_id' => (string) Str::uuid(),
                'project_id' => (string) Str::uuid(),
                'user_id'    => (string) Str::uuid(),
                'counted_at' => '2026-12-09 10:00:00',
                'created_at' => '2026-12-09 10:00:00',
            ]);
        } finally {
            $migration->up();
        }

        $this->assertSame('description', DB::table('project_portfolio_description_requests')->where('id', $id)->value('work'));
    }

    #[Test]
    public function running_the_migration_again_changes_nothing(): void
    {
        $this->assertReady();

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey('project_portfolio_change_notes', $before['columns'], 'premise: the migration has run');

        $this->migration()->up();

        $this->assertSame($before, $this->schemaSnapshot(), 'a second up() changes no column, type, default or index');
    }

    #[Test]
    public function rolling_back_removes_exactly_the_additions(): void
    {
        $this->assertReady();

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey('project_portfolio_change_notes', $before['columns'], 'premise: the migration has run');

        $expected = $before;
        foreach (self::NEW_TABLES as $table) {
            unset($expected['columns'][$table], $expected['indexes'][$table]);
        }
        foreach (array_keys(self::newLocationColumns()) as $column) {
            unset($expected['columns']['project_portfolio_locations'][$column]);
        }
        foreach (array_keys(self::newLaneColumns()) as $column) {
            unset($expected['columns']['project_portfolio_describe_lanes'][$column]);
        }
        foreach (array_keys(self::newLedgerColumns()) as $column) {
            unset($expected['columns']['project_portfolio_description_requests'][$column]);
        }

        $migration = $this->migration();
        try {
            $migration->down();

            $this->assertSame($expected, $this->schemaSnapshot(), 'down() drops the two tables and the sixteen columns, and nothing else');
        } finally {
            // Put the schema back for the other tests of this class.
            $migration->up();
        }

        $this->assertSame($before, $this->schemaSnapshot(), 'up() after down() restores the same schema');
    }

    #[Test]
    public function the_migrated_schema_equals_the_hand_declared_schema_column_for_column(): void
    {
        $this->assertReady();

        $tables = array_merge(self::NEW_TABLES, [
            'project_portfolio_locations',
            'project_portfolio_describe_lanes',
            'project_portfolio_description_requests',
        ]);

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
        $this->assertFileExists($this->migrationFile(), 'the change-note migration is part of the package');
        $migration = require $this->migrationFile();
        $this->assertIsObject($migration, 'the migration file returns a migration');

        return $migration;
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
