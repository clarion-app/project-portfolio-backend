<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Project descriptions.
 *
 * - Four bridged columns on the project record: the description, when and
 *   with which model it was produced, and the fingerprint of the material
 *   it was produced from.
 * - Five per-node columns on the location: the material fingerprint the
 *   last scan saw and the describe attempt bookkeeping.
 * - Four per-node tables: the analysis model setting, the run lane, the
 *   request ledger for the daily limit, and the model tests.
 *
 * Additive and idempotent: each column is guarded by hasColumn and each
 * table by hasTable, so running it twice changes nothing. down() drops
 * exactly these additions.
 *
 * tests/TestCase.php::declarePortfolioTables() declares the same columns
 * and tables for the SQLite fast suite and must stay identical, column for
 * column.
 *
 * No foreign keys: llm-client's servers are bridged and soft-delete, and the
 * project rows arrive and leave by replication.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const PROJECT_COLUMNS = [
        'description',
        'description_at',
        'description_model',
        'description_fingerprint',
    ];

    /** @var list<string> */
    private const LOCATION_COLUMNS = [
        'material_fingerprint',
        'describe_attempt_id',
        'describe_attempted_at',
        'describe_failed_at',
        'describe_reason',
    ];

    public function up(): void
    {
        $this->addColumns('project_portfolio_projects', [
            'description'             => fn (Blueprint $t) => $t->string('description', 1000)->nullable(),
            'description_at'          => fn (Blueprint $t) => $t->dateTime('description_at')->nullable(),
            'description_model'       => fn (Blueprint $t) => $t->string('description_model', 255)->nullable(),
            'description_fingerprint' => fn (Blueprint $t) => $t->char('description_fingerprint', 64)->nullable(),
        ]);

        $this->addColumns('project_portfolio_locations', [
            'material_fingerprint'  => fn (Blueprint $t) => $t->char('material_fingerprint', 64)->nullable(),
            'describe_attempt_id'   => fn (Blueprint $t) => $t->char('describe_attempt_id', 36)->nullable(),
            'describe_attempted_at' => fn (Blueprint $t) => $t->dateTime('describe_attempted_at')->nullable(),
            'describe_failed_at'    => fn (Blueprint $t) => $t->dateTime('describe_failed_at')->nullable(),
            'describe_reason'       => fn (Blueprint $t) => $t->string('describe_reason', 255)->nullable(),
        ]);

        if (! Schema::hasTable('project_portfolio_settings')) {
            Schema::create('project_portfolio_settings', function (Blueprint $table) {
                $table->uuid('node_id')->primary();
                $table->uuid('server_id')->nullable();
                $table->string('model', 255)->nullable();
                $table->dateTime('changed_at')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('project_portfolio_describe_lanes')) {
            Schema::create('project_portfolio_describe_lanes', function (Blueprint $table) {
                $table->uuid('node_id')->primary();
                $table->uuid('run_id')->nullable();
                $table->dateTime('run_started_at')->nullable();
                $table->unsignedInteger('run_budget')->default(0);
                $table->unsignedInteger('run_sent')->default(0);
                $table->text('run_skip_users')->nullable();
                $table->dateTime('run_ended_at')->nullable();
                $table->string('run_end_reason', 32)->nullable();
                $table->dateTime('backoff_until')->nullable();
                $table->char('queued_token', 36)->nullable();
                $table->dateTime('queued_at')->nullable();
                $table->char('attempt_id', 36)->nullable();
                $table->uuid('attempt_project_id')->nullable();
                $table->dateTime('attempt_started_at')->nullable();
                $table->dateTime('attempt_until')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('project_portfolio_description_requests')) {
            Schema::create('project_portfolio_description_requests', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('node_id');
                $table->char('attempt_id', 36)->unique();
                $table->uuid('project_id');
                $table->uuid('user_id');
                $table->dateTime('counted_at');
                $table->dateTime('created_at')->nullable();

                $table->index(['node_id', 'counted_at']);
            });
        }

        if (! Schema::hasTable('project_portfolio_model_tests')) {
            Schema::create('project_portfolio_model_tests', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('node_id');
                $table->uuid('user_id');
                $table->uuid('server_id');
                $table->string('model', 255);
                $table->string('state', 16);
                $table->char('token', 36)->nullable();
                $table->dateTime('queued_at')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->string('reason', 255)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();

                $table->unique(['node_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_portfolio_model_tests');
        Schema::dropIfExists('project_portfolio_description_requests');
        Schema::dropIfExists('project_portfolio_describe_lanes');
        Schema::dropIfExists('project_portfolio_settings');

        $this->dropColumns('project_portfolio_locations', self::LOCATION_COLUMNS);
        $this->dropColumns('project_portfolio_projects', self::PROJECT_COLUMNS);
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
