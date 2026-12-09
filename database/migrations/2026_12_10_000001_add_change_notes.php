<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change notes.
 *
 * - One bridged table: the change notes themselves.
 * - One per-node table: the plain-directory file listing a starting point
 *   was taken from.
 * - Fourteen per-node columns on the location: the starting point, what
 *   the last check saw, the hourly anchor after a move and the note
 *   attempt bookkeeping.
 * - One column on the run lane (the kind of the live attempt) and one on
 *   the request ledger (the kind of each counted request; rows written
 *   before this migration read `description`).
 *
 * Additive and idempotent: each column is guarded by hasColumn and each
 * table by hasTable, so running it twice changes nothing. down() drops
 * exactly these additions.
 *
 * tests/TestCase.php::declarePortfolioTables() declares the same columns
 * and tables for the SQLite fast suite and must stay identical, column for
 * column.
 *
 * No foreign keys: the notes and the projects arrive and leave by
 * replication.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const LOCATION_COLUMNS = [
        'note_base_kind',
        'note_base_fingerprint',
        'note_base_head_oid',
        'note_base_branch',
        'note_base_detached',
        'note_base_uncommitted_count',
        'note_base_at',
        'note_seen_fingerprint',
        'note_owed_since',
        'note_hour_from',
        'note_attempt_id',
        'note_attempted_at',
        'note_failed_at',
        'note_reason',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('project_portfolio_change_notes')) {
            Schema::create('project_portfolio_change_notes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('user_id')->index();
                $table->uuid('project_id');
                $table->string('text', 600);
                $table->dateTime('written_at');
                $table->dateTime('period_start');
                $table->dateTime('period_end');
                $table->string('model', 255);
                $table->string('change_kind', 24);
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
                $table->dateTime('deleted_at')->nullable();

                $table->index(['project_id', 'written_at']);
            });
        }

        if (! Schema::hasTable('project_portfolio_note_listings')) {
            Schema::create('project_portfolio_note_listings', function (Blueprint $table) {
                $table->uuid('node_id');
                $table->uuid('project_id');
                $table->char('fingerprint', 64);
                $table->mediumText('entries');
                $table->unsignedInteger('entry_count');
                $table->boolean('capped')->default(false);
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();

                $table->primary(['node_id', 'project_id']);
            });
        }

        $this->addColumns('project_portfolio_locations', [
            'note_base_kind'              => fn (Blueprint $t) => $t->string('note_base_kind', 8)->nullable(),
            'note_base_fingerprint'       => fn (Blueprint $t) => $t->char('note_base_fingerprint', 64)->nullable(),
            'note_base_head_oid'          => fn (Blueprint $t) => $t->string('note_base_head_oid', 64)->nullable(),
            'note_base_branch'            => fn (Blueprint $t) => $t->string('note_base_branch', 255)->nullable(),
            'note_base_detached'          => fn (Blueprint $t) => $t->boolean('note_base_detached')->default(false),
            'note_base_uncommitted_count' => fn (Blueprint $t) => $t->unsignedInteger('note_base_uncommitted_count')->nullable(),
            'note_base_at'                => fn (Blueprint $t) => $t->dateTime('note_base_at')->nullable(),
            'note_seen_fingerprint'       => fn (Blueprint $t) => $t->char('note_seen_fingerprint', 64)->nullable(),
            'note_owed_since'             => fn (Blueprint $t) => $t->dateTime('note_owed_since')->nullable(),
            'note_hour_from'              => fn (Blueprint $t) => $t->dateTime('note_hour_from')->nullable(),
            'note_attempt_id'             => fn (Blueprint $t) => $t->char('note_attempt_id', 36)->nullable(),
            'note_attempted_at'           => fn (Blueprint $t) => $t->dateTime('note_attempted_at')->nullable(),
            'note_failed_at'              => fn (Blueprint $t) => $t->dateTime('note_failed_at')->nullable(),
            'note_reason'                 => fn (Blueprint $t) => $t->string('note_reason', 255)->nullable(),
        ]);

        $this->addColumns('project_portfolio_describe_lanes', [
            'attempt_work' => fn (Blueprint $t) => $t->string('attempt_work', 16)->nullable(),
        ]);

        $this->addColumns('project_portfolio_description_requests', [
            'work' => fn (Blueprint $t) => $t->string('work', 16)->default('description'),
        ]);
    }

    public function down(): void
    {
        $this->dropColumns('project_portfolio_description_requests', ['work']);
        $this->dropColumns('project_portfolio_describe_lanes', ['attempt_work']);
        $this->dropColumns('project_portfolio_locations', self::LOCATION_COLUMNS);

        Schema::dropIfExists('project_portfolio_note_listings');
        Schema::dropIfExists('project_portfolio_change_notes');
    }

    /** @param array<string, callable(Blueprint): mixed> $columns */
    private function addColumns(string $table, array $columns): void
    {
        $missing = array_filter(
            $columns,
            static fn (string $name): bool => ! Schema::hasColumn($table, $name),
            ARRAY_FILTER_USE_KEY,
        );

        if ($missing === []) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($missing) {
            foreach ($missing as $define) {
                $define($blueprint);
            }
        });
    }

    /** @param list<string> $columns */
    private function dropColumns(string $table, array $columns): void
    {
        $present = array_values(array_filter(
            $columns,
            static fn (string $name): bool => Schema::hasColumn($table, $name),
        ));

        if ($present !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($present) {
                $blueprint->dropColumn($present);
            });
        }
    }
};
