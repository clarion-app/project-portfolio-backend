<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two package tables (spec 148, data-model.md).
 *
 * tests/TestCase.php::declarePortfolioTables() declares the same two tables
 * for the SQLite fast suite and must stay identical, column for column
 * (names, nullability, default; the type and length are pinned on the
 * engine side only).
 *
 * No foreign key from project_portfolio_locations to
 * project_portfolio_projects: a bridged row may arrive or be deleted by
 * replication, so a foreign key would refuse a legitimate write.
 *
 * Every datetime column is a real `datetime` (not `timestamp`), matching
 * the bridge's `Y-m-d H:i:s` format and the design's column table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_portfolio_projects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('node_id')->index();
            $table->char('location_key', 36)->index();
            $table->unsignedBigInteger('holder_epoch');
            $table->string('name', 120);
            $table->string('directory_name', 255);
            $table->string('kind', 8);
            $table->string('languages', 512)->nullable();
            $table->string('manifest_kind', 16)->nullable();
            $table->string('manifest_name', 120)->nullable();
            $table->string('manifest_description', 500)->nullable();
            $table->dateTime('first_seen_at');
            $table->dateTime('last_change_at')->nullable();
            $table->string('git_branch', 255)->nullable();
            $table->boolean('git_detached')->default(false);
            $table->boolean('git_has_upstream')->default(false);
            $table->unsignedInteger('git_ahead')->nullable();
            $table->unsignedInteger('git_behind')->nullable();
            $table->unsignedInteger('git_uncommitted')->nullable();
            $table->dateTime('git_uncommitted_since')->nullable();
            $table->dateTime('git_last_commit_at')->nullable();
            $table->string('git_last_commit_subject', 255)->nullable();
            $table->unsignedInteger('git_commits_7d')->nullable();
            $table->unsignedInteger('git_commits_30d')->nullable();
            $table->dateTime('plain_newest_mtime')->nullable();
            $table->unsignedInteger('file_count')->nullable();
            $table->boolean('file_count_capped')->default(false);
            $table->boolean('paused')->default(false);
            $table->boolean('missing')->default(false);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
        });

        Schema::create('project_portfolio_locations', function (Blueprint $table) {
            $table->uuid('node_id');
            $table->uuid('project_id');
            $table->unsignedBigInteger('holder_epoch');
            $table->text('path');
            $table->char('path_hash', 64);
            $table->dateTime('next_check_at');
            $table->dateTime('check_requested_at')->nullable();
            $table->dateTime('last_checked_at')->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->char('claim_token', 36)->nullable();
            $table->dateTime('claimed_until')->nullable();
            $table->char('fingerprint', 64)->nullable();
            $table->char('uncommitted_fingerprint', 64)->nullable();
            $table->dateTime('coalesced_publish_at')->nullable();
            $table->string('head_oid', 64)->nullable();
            $table->string('error_code', 32)->nullable();
            $table->string('error_message', 255)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->primary(['node_id', 'project_id']);
            $table->unique(['node_id', 'path_hash']);
            $table->index(['node_id', 'next_check_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_portfolio_locations');
        Schema::dropIfExists('project_portfolio_projects');
    }
};
