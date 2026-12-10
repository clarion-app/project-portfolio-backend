<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The package's two tables on the production engine.
 *
 * The harness has already run the package's own migrations, so the tests
 * read the migrated schema back from INFORMATION_SCHEMA and compare it
 * against the design's column table, written out here in full. The
 * migrated schema must also equal the fast suite's hand-declared
 * declarePortfolioTables() column for column (names, nullability,
 * default; the type and length are pinned on the engine side only).
 */
#[Group('real-db')]
class PortfolioMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_08_000001_create_project_portfolio_tables.php';

    private const UUID = [['char'], 36, 'NO', false, null];
    private const CHAR36 = [['char'], 36, 'NO', false, null];
    private const CHAR36_NULL = [['char'], 36, 'YES', false, null];
    private const CHAR64 = [['char'], 64, 'NO', false, null];
    private const CHAR64_NULL = [['char'], 64, 'YES', false, null];
    private const BIGINT = [['bigint'], null, 'NO', true, null];
    private const UINT = [['int'], null, 'YES', true, null];
    private const UINT_DEFAULT_ZERO = [['int'], null, 'NO', true, null];
    private const DT = [['datetime'], null, 'NO', false, null];
    private const DT_NULL = [['datetime'], null, 'YES', false, null];
    private const BOOL_DEFAULT_FALSE = [['tinyint'], null, 'NO', false, 'tinyint(1)'];

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function hasTable(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table);
    }

    /** @return array<string, array> */
    private static function projectColumns(): array
    {
        return [
            'id'                    => self::UUID,
            'user_id'               => self::UUID,
            'node_id'               => self::UUID,
            'location_key'          => self::CHAR36,
            'holder_epoch'          => self::BIGINT,
            'name'                  => [['varchar'], 120, 'NO', false, null],
            'directory_name'        => [['varchar'], 255, 'NO', false, null],
            'kind'                  => [['varchar'], 8, 'NO', false, null],
            'languages'             => [['varchar'], 512, 'YES', false, null],
            'manifest_kind'         => [['varchar'], 16, 'YES', false, null],
            'manifest_name'         => [['varchar'], 120, 'YES', false, null],
            'manifest_description'  => [['varchar'], 500, 'YES', false, null],
            'first_seen_at'         => self::DT,
            'last_change_at'        => self::DT_NULL,
            'git_branch'            => [['varchar'], 255, 'YES', false, null],
            'git_detached'          => self::BOOL_DEFAULT_FALSE,
            'git_has_upstream'      => self::BOOL_DEFAULT_FALSE,
            'git_ahead'             => self::UINT,
            'git_behind'            => self::UINT,
            'git_uncommitted'       => self::UINT,
            'git_uncommitted_since' => self::DT_NULL,
            'git_last_commit_at'    => self::DT_NULL,
            'git_last_commit_subject' => [['varchar'], 255, 'YES', false, null],
            'git_commits_7d'        => self::UINT,
            'git_commits_30d'       => self::UINT,
            'plain_newest_mtime'    => self::DT_NULL,
            'file_count'            => self::UINT,
            'file_count_capped'     => self::BOOL_DEFAULT_FALSE,
            'paused'                => self::BOOL_DEFAULT_FALSE,
            'missing'               => self::BOOL_DEFAULT_FALSE,
            'created_at'            => self::DT_NULL,
            'updated_at'            => self::DT_NULL,
            'description'           => [['varchar'], 1000, 'YES', false, null],
            'description_at'        => self::DT_NULL,
            'description_model'     => [['varchar'], 255, 'YES', false, null],
            'description_fingerprint' => self::CHAR64_NULL,
            'deleted_at'            => self::DT_NULL,
        ];
    }

    /** @return array<string, array> */
    private static function locationColumns(): array
    {
        return [
            'node_id'               => self::UUID,
            'project_id'            => self::UUID,
            'holder_epoch'          => self::BIGINT,
            'path'                  => [['text'], null, 'NO', false, null],
            'path_hash'             => self::CHAR64,
            'next_check_at'         => self::DT,
            'check_requested_at'    => self::DT_NULL,
            'last_checked_at'       => self::DT_NULL,
            'last_success_at'       => self::DT_NULL,
            'claim_token'           => self::CHAR36_NULL,
            'claimed_until'         => self::DT_NULL,
            'fingerprint'           => self::CHAR64_NULL,
            'uncommitted_fingerprint' => self::CHAR64_NULL,
            'coalesced_publish_at'  => self::DT_NULL,
            'head_oid'              => [['varchar'], 64, 'YES', false, null],
            'error_code'            => [['varchar'], 32, 'YES', false, null],
            'error_message'         => [['varchar'], 255, 'YES', false, null],
            'consecutive_failures'  => self::UINT_DEFAULT_ZERO,
            'material_fingerprint'  => self::CHAR64_NULL,
            'describe_attempt_id'   => self::CHAR36_NULL,
            'describe_attempted_at' => self::DT_NULL,
            'describe_failed_at'    => self::DT_NULL,
            'describe_reason'       => [['varchar'], 255, 'YES', false, null],
            'note_base_kind'        => [['varchar'], 8, 'YES', false, null],
            'note_base_fingerprint' => self::CHAR64_NULL,
            'note_base_head_oid'    => [['varchar'], 64, 'YES', false, null],
            'note_base_branch'      => [['varchar'], 255, 'YES', false, null],
            'note_base_detached'    => self::BOOL_DEFAULT_FALSE,
            'note_base_uncommitted_count' => self::UINT,
            'note_base_at'          => self::DT_NULL,
            'note_seen_fingerprint' => self::CHAR64_NULL,
            'note_owed_since'       => self::DT_NULL,
            'note_hour_from'        => self::DT_NULL,
            'note_attempt_id'       => self::CHAR36_NULL,
            'note_attempted_at'     => self::DT_NULL,
            'note_failed_at'        => self::DT_NULL,
            'note_reason'           => [['varchar'], 255, 'YES', false, null],
            'pull_enabled'          => [['tinyint'], null, 'NO', false, 'tinyint(1)'],
            'pull_next_at'          => self::DT_NULL,
            'pull_requested_at'     => self::DT_NULL,
            'pull_queued_token'     => self::CHAR36_NULL,
            'pull_queued_at'        => self::DT_NULL,
            'pull_attempt_id'       => self::CHAR36_NULL,
            'pull_started_at'       => self::DT_NULL,
            'pull_until'            => self::DT_NULL,
            'pull_phase'            => [['varchar'], 16, 'YES', false, null],
            'pull_update_from'      => [['varchar'], 64, 'YES', false, null],
            'pull_update_to'        => [['varchar'], 64, 'YES', false, null],
            'pull_result'           => [['varchar'], 32, 'YES', false, null],
            'pull_message'          => [['varchar'], 255, 'YES', false, null],
            'pull_result_at'        => self::DT_NULL,
            'pull_commits'          => self::UINT,
            'pull_ahead'            => self::UINT,
            'pull_behind'           => self::UINT,
            'pull_fetched_at'       => self::DT_NULL,
            'pull_failures'         => self::UINT_DEFAULT_ZERO,
            'pull_remote_key'       => self::CHAR64_NULL,
            'pull_interrupted_at'   => self::DT_NULL,
            'created_at'            => self::DT_NULL,
            'updated_at'            => self::DT_NULL,
        ];
    }

    #[Test]
    public function the_migration_file_is_part_of_the_package(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());
    }

    #[Test]
    public function the_two_tables_have_exactly_the_expected_columns(): void
    {
        $this->assertReady();

        $this->assertColumns('project_portfolio_projects', self::projectColumns());
        $this->assertColumns('project_portfolio_locations', self::locationColumns());
    }

    #[Test]
    public function the_columns_take_the_defaults_the_design_names(): void
    {
        $this->assertReady();

        foreach (['git_detached', 'git_has_upstream', 'file_count_capped', 'paused', 'missing'] as $column) {
            $this->assertSame('0', $this->defaultOf('project_portfolio_projects', $column), "{$column} defaults to false");
        }
        $this->assertSame('0', $this->defaultOf('project_portfolio_locations', 'consecutive_failures'), 'consecutive_failures defaults to 0');

        foreach ([
            'languages', 'manifest_kind', 'manifest_name', 'manifest_description',
            'last_change_at', 'git_branch', 'git_ahead', 'git_behind', 'git_uncommitted',
            'git_uncommitted_since', 'git_last_commit_at', 'git_last_commit_subject',
            'git_commits_7d', 'git_commits_30d', 'plain_newest_mtime', 'file_count',
        ] as $column) {
            $this->assertNoDefault('project_portfolio_projects', $column);
        }
        foreach ([
            'check_requested_at', 'last_checked_at', 'last_success_at', 'claim_token',
            'claimed_until', 'fingerprint', 'uncommitted_fingerprint',
            'coalesced_publish_at', 'head_oid', 'error_code', 'error_message',
        ] as $column) {
            $this->assertNoDefault('project_portfolio_locations', $column);
        }
    }

    #[Test]
    public function the_indexes_and_the_primary_keys_exist(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('project_portfolio_projects', ['id'], unique: true), 'primary key on id');
        $this->assertTrue($this->hasIndex('project_portfolio_projects', ['user_id'], unique: false), 'index(user_id)');
        $this->assertTrue($this->hasIndex('project_portfolio_projects', ['node_id'], unique: false), 'index(node_id)');
        $this->assertTrue($this->hasIndex('project_portfolio_projects', ['location_key'], unique: false), 'index(location_key), not unique');

        $this->assertTrue($this->hasIndex('project_portfolio_locations', ['node_id', 'project_id'], unique: true), 'primary key (node_id, project_id)');
        $this->assertTrue($this->hasIndex('project_portfolio_locations', ['node_id', 'path_hash'], unique: true), 'unique(node_id, path_hash)');
        $this->assertTrue($this->hasIndex('project_portfolio_locations', ['node_id', 'next_check_at'], unique: false), 'index(node_id, next_check_at)');
    }

    #[Test]
    public function the_locations_table_has_no_foreign_key_to_the_projects_table(): void
    {
        $this->assertReady();
        $this->assertTrue($this->hasTable('project_portfolio_locations'), 'premise: the table exists');

        $foreignKeys = DB::select(
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            ['project_portfolio_locations']
        );

        $this->assertSame(0, (int) $foreignKeys[0]->n, 'a bridged row may arrive or be deleted by replication, so there is no foreign key');
    }

    #[Test]
    public function the_migrated_schema_equals_the_hand_declared_schema_column_for_column(): void
    {
        $this->assertReady();

        foreach (self::PORTFOLIO_TABLES as $table) {
            $this->assertTrue($this->hasTable($table), "premise: the migration made {$table}");

            $declared = $this->declaredTable($table);
            $this->assertNotEmpty($declared, "premise: declarePortfolioTables() declares {$table}");

            $this->assertEqualsCanonicalizing(array_keys($declared), $this->columnNames($table), "{$table}: the same column names");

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

    /** @return list<string> */
    private function columnNames(string $table): array
    {
        return array_map(
            fn ($row) => $row->COLUMN_NAME,
            DB::select('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table])
        );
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

    /** @param array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool, 4: string|null}> $expected */
    private function assertColumns(string $table, array $expected): void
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
        $this->assertEqualsCanonicalizing(array_keys($expected), $this->columnNames($table), "{$table} has exactly the expected columns");
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }

    /** @return array<string, array{unique: bool, columns: list<string>}> */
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
}
