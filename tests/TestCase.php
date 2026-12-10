<?php

namespace Tests;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Tests\Support\LlmClientTables;
use Tests\Support\RecordingMultiChain;

/**
 * Fast-suite base (SQLite :memory:, bridge disabled).
 *
 * No migration is ever run here. Every table is declared by hand;
 * declarePortfolioTables() must stay identical, column for column, to
 * database/migrations/2026_12_08_000001_create_project_portfolio_tables.php
 * (plus the hand-declared backend local_nodes and the queue/cache tables).
 * The llm-client tables a one-shot model request touches are declared by
 * Support\LlmClientTables, copied column for column from llm-client's own
 * hand-declared test schema.
 */
abstract class TestCase extends BaseTestCase
{
    /** The two simulated nodes that coexist in one database under the composite (node_id, project_id) key. */
    public const NODE_A = '11111111-1111-4111-8111-111111111111';
    public const NODE_B = '22222222-2222-4222-8222-222222222222';

    protected function getPackageProviders($app): array
    {
        return [
            LlmClientServiceProvider::class,
            ProjectPortfolioServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        // This node's identity (backend's CLARION_NODE_ID); a fixed node A by
        // default, switched per test with asNode().
        $app['config']->set('clarion.node_id', self::NODE_A);

        // Disable bridge by default — tests opt in via enableRecordingBridge()
        $app['config']->set('eloquent-multichain-bridge.disabled', true);

        // Session-driver api guard so actingAs() works.
        $app['config']->set('auth.defaults.guard', 'api');
        $app['config']->set('auth.guards.api', [
            'driver'   => 'session',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model'  => User::class,
        ]);

        // A real database queue: tests dispatch the job and run it with
        // queue:work --once (drive the job, not the handler).
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 90,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.batching', [
            'database' => 'sqlite',
            'table'    => 'job_batches',
        ]);
        $app['config']->set('queue.failed', [
            'driver'   => 'database-uuids',
            'database' => 'sqlite',
            'table'    => 'failed_jobs',
        ]);

        // Database cache, so Cache::lock and ShouldBeUnique locks are real rows.
        $app['config']->set('cache.default', 'database');
        $app['config']->set('cache.stores.database', [
            'driver'          => 'database',
            'connection'      => null,
            'table'           => 'cache',
            'lock_connection' => null,
            'lock_table'      => 'cache_locks',
        ]);
    }

    protected function defineEnvironment($app): void
    {
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        // Stub multichain service (no-op by default)
        $app->singleton('multichain', function () {
            return new class {
                public function __call($method, $arguments) { return null; }
                public function publish($stream, $key, $value) { return 'stub-txid'; }
                public function liststreams($stream) { throw new \Exception('not found'); }
                public function create($type, $name, $private) { return null; }
                public function subscribe($stream) { return null; }
            };
        });
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('data_stream_registries', function (Blueprint $table) {
            $table->id();
            $table->string('class_name')->unique();
            $table->string('data_stream');
            $table->timestamps();
            $table->softDeletes();
        });

        $this->declarePortfolioTables();

        // The llm-client tables a one-shot model request reads and writes.
        LlmClientTables::declare();
    }

    /**
     * The package tables plus the hand-declared backend local_nodes and the
     * queue and cache tables. The two project_portfolio_* tables are declared
     * here, column for column, to match the package migration.
     */
    protected function declarePortfolioTables(): void
    {
        // The two package tables, column for column, identical to the package
        // migration (names, nullability, default; the type and length are
        // pinned on the engine side only).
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
            $table->string('description', 1000)->nullable();
            $table->dateTime('description_at')->nullable();
            $table->string('description_model', 255)->nullable();
            $table->char('description_fingerprint', 64)->nullable();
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
            $table->char('material_fingerprint', 64)->nullable();
            $table->char('describe_attempt_id', 36)->nullable();
            $table->dateTime('describe_attempted_at')->nullable();
            $table->dateTime('describe_failed_at')->nullable();
            $table->string('describe_reason', 255)->nullable();
            $table->string('note_base_kind', 8)->nullable();
            $table->char('note_base_fingerprint', 64)->nullable();
            $table->string('note_base_head_oid', 64)->nullable();
            $table->string('note_base_branch', 255)->nullable();
            $table->boolean('note_base_detached')->default(false);
            $table->unsignedInteger('note_base_uncommitted_count')->nullable();
            $table->dateTime('note_base_at')->nullable();
            $table->char('note_seen_fingerprint', 64)->nullable();
            $table->dateTime('note_owed_since')->nullable();
            $table->dateTime('note_hour_from')->nullable();
            $table->char('note_attempt_id', 36)->nullable();
            $table->dateTime('note_attempted_at')->nullable();
            $table->dateTime('note_failed_at')->nullable();
            $table->string('note_reason', 255)->nullable();
            $table->boolean('pull_enabled')->default(true);
            $table->dateTime('pull_next_at')->nullable();
            $table->dateTime('pull_requested_at')->nullable();
            $table->char('pull_queued_token', 36)->nullable();
            $table->dateTime('pull_queued_at')->nullable();
            $table->char('pull_attempt_id', 36)->nullable();
            $table->dateTime('pull_started_at')->nullable();
            $table->dateTime('pull_until')->nullable();
            $table->string('pull_phase', 16)->nullable();
            $table->string('pull_update_from', 64)->nullable();
            $table->string('pull_update_to', 64)->nullable();
            $table->string('pull_result', 32)->nullable();
            $table->string('pull_message', 255)->nullable();
            $table->dateTime('pull_result_at')->nullable();
            $table->unsignedInteger('pull_commits')->nullable();
            $table->unsignedInteger('pull_ahead')->nullable();
            $table->unsignedInteger('pull_behind')->nullable();
            $table->dateTime('pull_fetched_at')->nullable();
            $table->unsignedInteger('pull_failures')->default(0);
            $table->char('pull_remote_key', 64)->nullable();
            $table->dateTime('pull_interrupted_at')->nullable();

            $table->primary(['node_id', 'project_id']);
            $table->unique(['node_id', 'path_hash']);
            $table->index(['node_id', 'next_check_at']);
            $table->index(['node_id', 'pull_next_at'], 'project_portfolio_locations_pull_due');
        });

        // The four per-node description tables, identical to the
        // description migration.
        Schema::create('project_portfolio_settings', function (Blueprint $table) {
            $table->uuid('node_id')->primary();
            $table->uuid('server_id')->nullable();
            $table->string('model', 255)->nullable();
            $table->dateTime('changed_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });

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
            $table->string('attempt_work', 16)->nullable();
        });

        Schema::create('project_portfolio_description_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('node_id');
            $table->char('attempt_id', 36)->unique();
            $table->uuid('project_id');
            $table->uuid('user_id');
            $table->dateTime('counted_at');
            $table->dateTime('created_at')->nullable();
            $table->string('work', 16)->default('description');

            $table->index(['node_id', 'counted_at']);
        });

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

        // The two change-note tables, identical to the change-note migration.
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

        // The per-node settings table, identical to the node settings
        // migration.
        Schema::create('project_portfolio_node_settings', function (Blueprint $table) {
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

        // The backend's local_nodes (node_id unique, name), declared by hand so
        // the holding node's name can be tested with and without a row.
        Schema::create('local_nodes', function (Blueprint $table) {
            $table->id();
            $table->uuid('node_id')->unique();
            $table->string('name');
            $table->string('backend_url');
            $table->string('wallet_address')->nullable();
            $table->timestamps();
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }

    /**
     * Turn the bridge on with a recording spy in place of MultiChain.
     *
     * The bridged models name their own $stream, so no data_stream_registries
     * row is needed.
     */
    public function enableRecordingBridge(): RecordingMultiChain
    {
        $spy = new RecordingMultiChain();
        $this->app->singleton('multichain', fn () => $spy);
        // The facade caches the resolved instance.
        \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);

        return $spy;
    }

    protected function makeUser(array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'id'       => (string) Str::uuid(),
            'name'     => 'Test User '.Str::random(6),
            'email'    => Str::random(10).'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }

    /** The package's API URL for $path (prefix from extra.clarion.app-name). */
    protected function api(string $path): string
    {
        return '/api/clarion-app/project-portfolio'.$path;
    }

    /**
     * One real queue worker takes one job off the database queue (drive the
     * job, not the handler). A job must already be queued.
     */
    protected function workQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');

        // Each job starts with fresh scoped instances, as on a real worker:
        // the daemon forgets them before every job and `--once` is a process
        // of its own. In-process `--once` skips that, so without it a scoped
        // service (llm-client's budget gate, which remembers an admission
        // for the rest of its job) would carry one job's state into the next.
        $this->app->forgetScopedInstances();

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) config('project-portfolio.queue', 'default'),
        ]);
    }

    /** Run one scheduled sweep of the package's scan command. */
    protected function runScan(): int
    {
        return Artisan::call('project-portfolio:scan');
    }

    /** Switch "this node" to $nodeId (an empty id simulates an unset node). */
    protected function asNode(string $nodeId): void
    {
        config(['clarion.node_id' => $nodeId]);
    }

    /** Set the allowed roots (:-separated); no arguments clears them. */
    protected function allowRoots(string ...$dirs): void
    {
        config(['project-portfolio.allowed_roots' => implode(':', $dirs)]);
    }

    /** @return list<array> the decoded payloads of the jobs waiting on the database queue */
    protected function queuedJobPayloads(): array
    {
        return DB::table('jobs')->orderBy('id')->pluck('payload')
            ->map(fn ($payload) => json_decode((string) $payload, true))
            ->all();
    }

    protected function assertNoFailedJobs(): void
    {
        $failures = DB::table('failed_jobs')->pluck('exception')
            ->map(fn ($e) => strtok((string) $e, "\n"))
            ->all();

        $this->assertSame([], $failures, "no queued job may fail; failed:\n".implode("\n", $failures));
    }
}
