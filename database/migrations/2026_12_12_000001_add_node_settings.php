<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Node settings.
 *
 * One per-node table, never bridged: the six settings a person can save on
 * the Settings screen for this node. Each column is NULL until saved, and
 * NULL means the node's configuration applies. allowed_locations holds a
 * JSON list of strings (a saved empty list allows nothing); the longest
 * list (100 entries of 4,096 bytes) needs MEDIUMTEXT.
 *
 * Additive and idempotent: the table is guarded by hasTable, so running it
 * twice changes nothing. down() drops exactly this table.
 *
 * tests/TestCase.php::declarePortfolioTables() declares the same columns
 * for the SQLite fast suite and must stay identical, column for column.
 *
 * Read by primary key only: no other index and no foreign key.
 */
return new class extends Migration
{
    private const TABLE = 'project_portfolio_node_settings';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->uuid('node_id')->primary();
            $table->mediumText('allowed_locations')->nullable();
            $table->boolean('pull_enabled')->nullable();
            $table->unsignedInteger('pull_interval_minutes')->nullable();
            $table->unsignedInteger('scan_interval_minutes')->nullable();
            $table->unsignedInteger('requests_per_run')->nullable();
            $table->unsignedInteger('requests_per_day')->nullable();
            $table->dateTime('changed_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
