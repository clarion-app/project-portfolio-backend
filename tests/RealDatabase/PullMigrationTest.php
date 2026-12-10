<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The git pull migration on the production engine.
 *
 * The harness has already run llm-client's migrations and the package's,
 * on the same throwaway database. The tests read the migrated schema back
 * from INFORMATION_SCHEMA and compare it with the design's column table,
 * written out here in full; check that a location row written before the
 * migration reads pulling on and every other pull column empty afterwards;
 * that running the migration again changes nothing and rolling it back
 * removes exactly the 21 columns and the index; and compare the migrated
 * location table with the fast suite's hand-declared one.
 */
#[Group('real-db')]
class PullMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_11_000001_add_git_pull.php';

    private const TABLE = 'project_portfolio_locations';

    private const INDEX = 'project_portfolio_locations_pull_due';

    private const CHAR36_NULL = [['char'], 36, 'YES', false, null];
    private const CHAR64_NULL = [['char'], 64, 'YES', false, null];
    private const DT_NULL = [['datetime'], null, 'YES', false, null];
    private const UINT_NULL = [['int'], null, 'YES', true, null];

    /** @return array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool, 4: string|null}> the 21 pull columns */
    private static function pullColumns(): array
    {
        return [
            'pull_enabled'        => [['tinyint'], null, 'NO', false, 'tinyint(1)'],
            'pull_next_at'        => self::DT_NULL,
            'pull_requested_at'   => self::DT_NULL,
            'pull_queued_token'   => self::CHAR36_NULL,
            'pull_queued_at'      => self::DT_NULL,
            'pull_attempt_id'     => self::CHAR36_NULL,
            'pull_started_at'     => self::DT_NULL,
            'pull_until'          => self::DT_NULL,
            'pull_phase'          => [['varchar'], 16, 'YES', false, null],
            'pull_update_from'    => [['varchar'], 64, 'YES', false, null],
            'pull_update_to'      => [['varchar'], 64, 'YES', false, null],
            'pull_result'         => [['varchar'], 32, 'YES', false, null],
            'pull_message'        => [['varchar'], 255, 'YES', false, null],
            'pull_result_at'      => self::DT_NULL,
            'pull_commits'        => self::UINT_NULL,
            'pull_ahead'          => self::UINT_NULL,
            'pull_behind'         => self::UINT_NULL,
            'pull_fetched_at'     => self::DT_NULL,
            'pull_failures'       => [['int'], null, 'NO', true, null],
            'pull_remote_key'     => self::CHAR64_NULL,
            'pull_interrupted_at' => self::DT_NULL,
        ];
    }

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    #[Test]
    public function the_location_gains_the_21_pull_columns_with_the_design_types(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the pull migration is part of the package');
        $this->assertCount(21, self::pullColumns(), 'premise: the design names 21 columns');

        $this->assertColumnsInclude(self::TABLE, self::pullColumns());

        $this->assertSame('1', $this->defaultOf(self::TABLE, 'pull_enabled'), 'pulling is on by default');
        $this->assertSame('0', $this->defaultOf(self::TABLE, 'pull_failures'), 'no failures by default');
        foreach (array_keys(self::pullColumns()) as $column) {
            if ($column !== 'pull_enabled' && $column !== 'pull_failures') {
                $this->assertNoDefault(self::TABLE, $column);
            }
        }
    }

    #[Test]
    public function the_due_index_is_on_node_and_next_pull(): void
    {
        $this->assertReady();

        $indexes = $this->indexes(self::TABLE);
        $this->assertArrayHasKey(self::INDEX, $indexes, 'the index is named '.self::INDEX);
        $this->assertSame(['node_id', 'pull_next_at'], $indexes[self::INDEX]['columns']);
        $this->assertFalse($indexes[self::INDEX]['unique'], 'the due index is not unique');
        $this->assertSame(0, $this->foreignKeyCount(self::TABLE), 'still no foreign key on the location');
    }

    #[Test]
    public function a_location_written_before_the_migration_reads_pulling_on_and_nothing_else(): void
    {
        $this->assertReady();
        $this->assertNotNull($this->column(self::TABLE, 'pull_enabled'), 'premise: the migration added pull_enabled');

        $migration = $this->migration();
        $projectId = (string) Str::uuid();
        try {
            $migration->down();
            $this->assertNull($this->column(self::TABLE, 'pull_enabled'), 'premise: the location is back to its earlier shape');

            DB::table(self::TABLE)->insert([
                'node_id'       => self::NODE_A,
                'project_id'    => $projectId,
                'holder_epoch'  => 1,
                'path'          => '/srv/code/existing',
                'path_hash'     => hash('sha256', '/srv/code/existing'),
                'next_check_at' => '2026-12-09 10:00:00',
                'created_at'    => '2026-12-09 10:00:00',
                'updated_at'    => '2026-12-09 10:00:00',
            ]);
        } finally {
            $migration->up();
        }

        $row = (array) DB::table(self::TABLE)->where('node_id', self::NODE_A)->where('project_id', $projectId)->first();
        $this->assertNotSame([], $row, 'the existing row is still there');
        $this->assertSame(1, (int) $row['pull_enabled'], 'an existing row is on');
        $this->assertSame(0, (int) $row['pull_failures'], 'an existing row has no failures');
        foreach (array_keys(self::pullColumns()) as $column) {
            $this->assertArrayHasKey($column, $row);
            if ($column !== 'pull_enabled' && $column !== 'pull_failures') {
                $this->assertNull($row[$column], "{$column} starts empty on an existing row");
            }
        }
    }

    #[Test]
    public function running_the_migration_again_changes_nothing(): void
    {
        $this->assertReady();

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey('pull_enabled', $before['columns'][self::TABLE] ?? [], 'premise: the migration has run');

        $this->migration()->up();

        $this->assertSame($before, $this->schemaSnapshot(), 'a second up() changes no column, type, default or index');
    }

    #[Test]
    public function rolling_back_removes_exactly_the_21_columns_and_the_index(): void
    {
        $this->assertReady();

        $before = $this->schemaSnapshot();
        $this->assertArrayHasKey('pull_enabled', $before['columns'][self::TABLE] ?? [], 'premise: the migration has run');
        $this->assertArrayHasKey(self::INDEX, $before['indexes'][self::TABLE] ?? [], 'premise: the migration added the index');

        $expected = $before;
        foreach (array_keys(self::pullColumns()) as $column) {
            unset($expected['columns'][self::TABLE][$column]);
        }
        unset($expected['indexes'][self::TABLE][self::INDEX]);

        $migration = $this->migration();
        try {
            $migration->down();

            $this->assertSame($expected, $this->schemaSnapshot(), "down() drops the 21 columns and the index, and nothing else (the change notes' schema is back)");
        } finally {
            // Put the schema back for the other tests.
            $migration->up();
        }

        $this->assertSame($before, $this->schemaSnapshot(), 'up() after down() restores the same schema');
    }

    #[Test]
    public function the_migrated_location_equals_the_hand_declared_one_column_for_column(): void
    {
        $this->assertReady();

        $declared = $this->declaredTable(self::TABLE);
        $this->assertNotEmpty($declared, 'declarePortfolioTables() declares the location');
        foreach (array_keys(self::pullColumns()) as $column) {
            $this->assertArrayHasKey($column, $declared, "declarePortfolioTables() declares {$column}");
        }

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

        $declaredIndexes = $this->declaredIndexes(self::TABLE);
        $this->assertContains(['node_id', 'pull_next_at'], $declaredIndexes, 'declarePortfolioTables() declares the due index');
    }

    // --- helpers ---

    private function migration(): object
    {
        $this->assertFileExists($this->migrationFile(), 'the pull migration is part of the package');
        $migration = require $this->migrationFile();
        $this->assertIsObject($migration, 'the migration file returns a migration');

        return $migration;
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
        return $this->withDeclaredSchema(function () use ($table): array {
            $columns = [];
            foreach (DB::connection('declared')->select("PRAGMA table_info({$table})") as $row) {
                $columns[$row->name] = ['notnull' => (int) $row->notnull, 'dflt_value' => $row->dflt_value];
            }

            return $columns;
        });
    }

    /** @return list<list<string>> the column lists of the hand-declared indexes of a table */
    private function declaredIndexes(string $table): array
    {
        return $this->withDeclaredSchema(function () use ($table): array {
            $indexes = [];
            foreach (DB::connection('declared')->select("PRAGMA index_list({$table})") as $index) {
                $columns = [];
                foreach (DB::connection('declared')->select("PRAGMA index_info(\"{$index->name}\")") as $info) {
                    $columns[(int) $info->seqno] = $info->name;
                }
                ksort($columns);
                $indexes[] = array_values($columns);
            }

            return $indexes;
        });
    }

    private function withDeclaredSchema(callable $read): array
    {
        $previous = config('database.default');
        config(['database.connections.declared' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        try {
            config(['database.default' => 'declared']);
            DB::purge('declared');
            $declarer = new class('declared') extends TestCase {
            };
            (new \ReflectionMethod(TestCase::class, 'declarePortfolioTables'))->invoke($declarer);

            return $read();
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
