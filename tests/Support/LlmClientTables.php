<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The llm-client tables the fast suite needs for llm-client's real one-shot
 * request path (ask() against a stand-in server), declared by hand: the fast
 * suite never runs a migration.
 *
 * Each table is copied column for column from llm-client's own
 * tests/TestCase.php. Only the tables the one-shot path reads or writes are
 * here (found test-first: a test that reaches another one fails naming it).
 */
final class LlmClientTables
{
    /** The tables declared here, in declaration order. */
    public const TABLES = [
        'llm_servers',
        'language_models',
        'llm_role_assignments',
        'spending_ceilings',
        'agent_runs',
        'model_prices',
        'usage_records',
        'agent_run_steps',
        'usage_summaries',
        'agent_run_actions',
        'agent_run_status_messages',
        'cost_reservations',
        'cost_summaries',
        'task_budgets',
        'agent_run_resume_events',
        'agent_questions',
    ];

    public static function declare(): void
    {
        self::create('llm_servers', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('server_url')->nullable();
            $table->string('token')->nullable();
            $table->string('provider_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        self::create('language_models', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('server_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();

            $table->index('server_id');
        });

        self::create('llm_role_assignments', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('role', 20);
            $table->uuid('user_id');
            $table->uuid('server_id');
            $table->string('model', 255);
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();

            $table->unique(['role', 'user_id']);
            $table->index('server_id');
        });

        self::create('spending_ceilings', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('scope_type', 16);
            $table->uuid('scope_id');
            $table->decimal('amount', 20, 10)->nullable();
            $table->string('period_type', 8);
            $table->string('enforcement_mode', 8);
            $table->decimal('approach_threshold', 5, 4)->default(0.8);
            $table->boolean('waived')->default(false);
            $table->timestamps();
            $table->softDeletes();

            // Plain index, not unique — see the migration's own comment.
            $table->index(['scope_type', 'scope_id']);
        });

        self::create('agent_runs', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->enum('kind', ['interactive', 'system_initiated']);
            $table->uuid('user_id');
            $table->uuid('conversation_id')->nullable();
            $table->string('source', 64)->nullable();
            $table->enum('end_state', ['in_progress', 'completed', 'failed', 'stopped_early', 'abandoned'])->default('in_progress');
            $table->string('end_reason', 256)->nullable();
            $table->timestamp('started_at', 6);
            $table->timestamp('ended_at', 6)->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->unsignedInteger('step_count')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->boolean('is_streamed')->default(false);
            $table->unsignedBigInteger('first_output_ms')->nullable();
            $table->string('model', 128)->nullable();
            $table->string('agent_id', 255)->nullable();
            $table->unsignedBigInteger('model_wait_ms')->nullable();
            $table->unsignedBigInteger('tool_exec_ms')->nullable();
            $table->unsignedBigInteger('confirm_wait_ms')->nullable();
            $table->unsignedBigInteger('product_ms')->nullable();

            // Resumable long tasks.
            $table->unsignedTinyInteger('checkpoint_version')->nullable();
            $table->string('resume_mode', 8)->nullable();
            $table->string('resume_driver', 16)->nullable();
            $table->text('resume_options')->nullable();
            $table->string('resume_state', 24)->nullable();
            $table->uuid('dispatch_id')->nullable();
            $table->uuid('lease_holder')->nullable();
            $table->timestamp('lease_expires_at', 6)->nullable();
            $table->timestamp('last_progress_at', 6)->nullable();
            $table->timestamp('interrupted_at', 6)->nullable();
            $table->unsignedSmallInteger('consecutive_interruptions')->default(0);
            $table->unsignedInteger('resume_count')->default(0);
            $table->unsignedTinyInteger('provider_attempts')->default(0);
            $table->timestamp('provider_first_failure_at', 6)->nullable();
            $table->timestamp('next_attempt_at', 6)->nullable();
            $table->timestamp('cancelled_at', 6)->nullable();

            // Progress on every channel: the run's last sign of life.
            $table->timestamp('last_alive_at', 6)->nullable();

            $table->index('conversation_id');
            $table->index(['user_id', 'started_at']);
            $table->index(['end_state', 'started_at']);
            $table->index(['model', 'started_at']);
            $table->index(['agent_id', 'started_at']);
            $table->index(['end_state', 'resume_state', 'lease_expires_at']);
            $table->index(['end_state', 'next_attempt_at']);
        });

        self::create('model_prices', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_type', 32);
            $table->string('model', 128);
            $table->decimal('reused_input_rate', 14, 8);
            $table->decimal('fresh_input_rate', 14, 8);
            $table->decimal('output_rate', 14, 8);
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['provider_type', 'model', 'effective_from']);
        });

        self::create('usage_records', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id')->nullable();
            $table->uuid('user_id');
            $table->uuid('attempt_group_id');
            $table->string('agent_id', 255)->nullable();
            $table->uuid('run_id')->nullable();
            $table->integer('input_tokens')->nullable()->default(0);
            $table->integer('output_tokens')->nullable()->default(0);
            $table->integer('total_tokens')->nullable()->default(0);
            $table->integer('reused_input_tokens')->nullable();
            $table->boolean('reused_input_estimated')->default(false);
            $table->boolean('reused_input_adjusted')->default(false);
            $table->boolean('input_estimated')->default(false);
            $table->boolean('output_estimated')->default(false);
            $table->string('model', 128)->nullable();
            $table->string('provider_type', 32)->nullable();
            $table->json('co_member_tags')->nullable();
            $table->uuid('model_price_id')->nullable();
            $table->decimal('reused_input_cost', 20, 10)->nullable();
            $table->decimal('fresh_input_cost', 20, 10)->nullable();
            $table->decimal('output_cost', 20, 10)->nullable();
            $table->decimal('total_cost', 20, 10)->nullable();
            $table->boolean('cost_unpriced')->default(false);
            $table->boolean('cost_estimated')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->uuid('task_budget_id')->nullable();
            $table->string('source', 64)->nullable();
            $table->uuid('server_id')->nullable();
            $table->string('server_name', 255)->nullable();

            $table->index('conversation_id');
            $table->index('user_id');
            $table->index('attempt_group_id');
            $table->index(['user_id', 'created_at']);
            $table->index('run_id');
            $table->index('agent_id');
            $table->index('task_budget_id');
        });

        self::create('agent_run_steps', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('run_id');
            $table->unsignedInteger('position');
            $table->uuid('attempt_group_id')->nullable();
            $table->enum('end_state', ['in_progress', 'completed', 'failed', 'stopped_early', 'abandoned'])->default('in_progress');
            $table->string('end_reason', 256)->nullable();
            $table->timestamp('started_at', 6);
            $table->timestamp('ended_at', 6)->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('wait_ms')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(1);

            // Resumable long tasks.
            $table->unsignedInteger('iteration')->nullable();
            $table->string('checkpoint_state', 16)->nullable();
            $table->text('checkpoint')->nullable();
            $table->uuid('message_id')->nullable();

            $table->unique(['run_id', 'position']);
            $table->index('attempt_group_id');
            $table->index(['run_id', 'started_at']);
        });

        self::create('usage_summaries', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->enum('entity_type', ['conversation', 'user']);
            $table->uuid('entity_id');
            $table->bigInteger('input_tokens')->default(0);
            $table->bigInteger('output_tokens')->default(0);
            $table->bigInteger('total_tokens')->default(0);
            $table->bigInteger('estimated_input_tokens')->default(0);
            $table->bigInteger('estimated_output_tokens')->default(0);
            $table->bigInteger('estimated_total_tokens')->default(0);
            $table->integer('request_count')->default(0);
            $table->timestamp('updated_at')->useCurrent();

            $table->unique(['entity_type', 'entity_id']);
            $table->index(['entity_type', 'updated_at']);
        });

        self::create('agent_run_actions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('run_id');
            $table->uuid('step_id');
            // Kept in step with the agent_run_actions ENUM in production
            // (see the add_*_to_agent_run_actions_action_type_enum
            // migrations). SQLite renders this as a CHECK constraint, so
            // a value missing here is genuinely rejected at INSERT time
            // rather than quietly accepted.
            $table->enum('action_type', ['llm_request', 'tool_invocation', 'context_reshape', 'delegation', 'notification']);
            $table->string('target', 256)->nullable();
            $table->uuid('attempt_group_id')->nullable();
            $table->uuid('parent_action_id')->nullable();
            $table->enum('outcome', ['in_progress', 'awaiting_confirmation', 'success', 'failure', 'unfinished'])->default('in_progress');
            $table->string('failure_reason', 512)->nullable();
            $table->timestamp('paused_at', 6)->nullable();
            $table->timestamp('started_at', 6);
            $table->timestamp('ended_at', 6)->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->text('content')->nullable();
            $table->timestamp('created_at')->useCurrent();

            // Resumable long tasks.
            $table->string('tool_call_id', 255)->nullable();

            $table->index(['run_id', 'started_at']);
            $table->index(['step_id', 'started_at']);
            $table->index('attempt_group_id');
            $table->index('parent_action_id');
            $table->index(['run_id', 'outcome']);
            $table->index(['action_type', 'started_at']);
            $table->index(['attempt_group_id', 'target']);
            $table->index(['run_id', 'tool_call_id']);
        });

        self::create('agent_run_status_messages', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('run_id')->unique();
            $table->uuid('conversation_id');
            $table->string('channel', 50);
            $table->string('mode', 8);
            $table->string('message_ref', 255)->nullable();
            $table->unsignedSmallInteger('messages_sent')->default(0);
            $table->unsignedInteger('edits')->default(0);
            $table->string('last_state', 32)->nullable();
            $table->char('last_signature', 64)->nullable();
            $table->timestamp('last_emitted_at', 6)->nullable();
            $table->timestamp('last_refreshed_at', 6)->nullable();
            $table->unsignedTinyInteger('consecutive_edit_failures')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->string('last_failure_reason', 512)->nullable();
            $table->timestamp('last_failure_at', 6)->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestamp('claimed_until', 6)->nullable();
            $table->timestamp('finalized_at', 6)->nullable();
            $table->timestamp('created_at', 6)->nullable();
            $table->timestamp('updated_at', 6)->nullable();

            $table->index(['finalized_at', 'claimed_until']);
            $table->index('conversation_id');
        });

        self::create('cost_reservations', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->json('scope_keys');
            $table->uuid('user_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->uuid('run_id')->nullable();
            $table->string('work_kind', 16);
            $table->decimal('estimated_amount', 20, 10);
            $table->decimal('actual_amount', 20, 10)->nullable();
            $table->string('status', 16);
            $table->timestamp('held_at');
            $table->timestamp('resolved_at')->nullable();

            $table->index(['status', 'held_at']);
            $table->index(['run_id']);
        });

        self::create('cost_summaries', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->enum('entity_type', ['conversation', 'user', 'agent']);
            $table->string('entity_id', 255);
            $table->uuid('user_id');
            $table->date('period_date');
            $table->integer('request_count')->default(0);
            $table->decimal('priced_cost_total', 20, 10)->default(0);
            $table->integer('zero_priced_request_count')->default(0);
            $table->integer('unpriced_request_count')->default(0);
            $table->bigInteger('unpriced_total_tokens')->default(0);
            $table->integer('estimated_request_count')->default(0);
            $table->timestamp('updated_at')->useCurrent();

            $table->unique(['entity_type', 'entity_id', 'user_id', 'period_date']);
            $table->index(['entity_type', 'period_date']);
        });

        self::create('task_budgets', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->nullable();
            $table->uuid('root_conversation_id');
            $table->uuid('root_run_id')->nullable();
            $table->uuid('managed_task_id')->nullable();
            $table->string('scope', 16);
            $table->boolean('unattended')->default(false);
            $table->string('state', 16)->default('running');
            $table->string('end_reason', 256)->nullable();
            $table->unsignedInteger('max_steps');
            $table->string('max_steps_origin', 32);
            $table->unsignedInteger('original_max_steps');
            $table->decimal('max_spend', 20, 10);
            $table->string('max_spend_origin', 32);
            $table->decimal('original_max_spend', 20, 10);
            $table->unsignedInteger('steps_used')->default(0);
            $table->decimal('approach_threshold', 5, 4);
            $table->timestamp('steps_approach_noticed_at', 6)->nullable();
            $table->timestamp('spend_approach_noticed_at', 6)->nullable();
            $table->timestamp('paused_at', 6)->nullable();
            $table->string('pause_reason', 16)->nullable();
            $table->uuid('paused_run_id')->nullable();
            $table->unsignedInteger('paused_iteration')->nullable();
            $table->string('resume_mode', 8)->nullable();
            $table->unsignedInteger('paused_steps_used')->nullable();
            $table->decimal('paused_spend', 20, 10)->nullable();
            $table->uuid('prompt_question_id')->nullable();
            $table->timestamp('ended_at', 6)->nullable();
            $table->timestamp('created_at', 6)->nullable();
            $table->timestamp('updated_at', 6)->nullable();

            $table->index('root_conversation_id');
            $table->index(['user_id', 'updated_at']);
            $table->index(['state', 'updated_at']);
            $table->index('managed_task_id');
            $table->index('prompt_question_id');
            $table->index('root_run_id');
            $table->index('paused_run_id');
        });

        self::create('agent_run_resume_events', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('run_id');
            $table->string('kind', 32);
            $table->unsignedInteger('step_position')->nullable();
            $table->unsignedInteger('attempt')->nullable();
            $table->text('payload');
            $table->timestamp('created_at', 6);

            $table->index(['run_id', 'created_at']);
        });

        self::create('agent_questions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->uuid('user_id');
            $table->uuid('pending_conversation_id')->nullable();
            $table->uuid('run_id')->nullable();
            $table->uuid('step_id')->nullable();
            $table->uuid('action_id')->nullable();
            $table->uuid('paused_message_id');
            $table->uuid('display_message_id')->nullable();
            $table->string('tool_call_id', 128);
            $table->string('channel', 50);
            $table->string('resume_mode', 8);
            $table->text('question');
            $table->json('choices');
            $table->boolean('allow_multiple')->default(false);
            $table->string('state', 16)->default('pending');
            $table->timestamp('asked_at', 6);
            $table->timestamp('expires_at', 6);
            $table->timestamp('delivered_at', 6)->nullable();
            $table->string('delivery_failure_reason', 512)->nullable();
            $table->timestamp('resolved_at', 6)->nullable();
            $table->text('answer_raw')->nullable();
            $table->json('answer_selected')->nullable();
            $table->uuid('answered_by')->nullable();
            $table->uuid('answer_message_id')->nullable();
            $table->timestamp('resumed_at', 6)->nullable();
            $table->timestamps();
            $table->longText('preamble')->nullable();
            $table->string('presentation', 16)->nullable();
            $table->string('presentation_fallback_reason', 32)->nullable();
            $table->string('answer_method', 24)->nullable();
            $table->string('unanswered_policy', 32)->nullable();
            $table->boolean('consequential')->default(false);
            $table->text('assumed_answer_raw')->nullable();
            $table->json('assumed_answer_selected')->nullable();
            $table->integer('requested_wait_minutes')->nullable();
            $table->unsignedInteger('effective_wait_minutes')->nullable();
            $table->timestamp('stopped_at', 6)->nullable();
            $table->timestamp('late_reply_noticed_at', 6)->nullable();
            $table->string('origin', 16)->nullable();
            $table->uuid('task_budget_id')->nullable();

            $table->unique('pending_conversation_id');
            $table->index('task_budget_id');
            $table->index('conversation_id');
            $table->index(['state', 'expires_at']);
            $table->index(['state', 'resumed_at', 'resolved_at']);
            $table->index(['conversation_id', 'asked_at']);
            $table->index('run_id');
            $table->index(['user_id', 'channel', 'state']);
        });
    }

    /**
     * operation_search_index as llm-client's three migrations leave it
     * (create; add type and prompt_content, method and path nullable; add
     * coding_project_id, package_name nullable). The FULLTEXT index is left
     * out: SQLite cannot hold one. Declared only by the tests that run the
     * real reindex, so it is not in TABLES.
     */
    public static function declareOperationSearchIndex(): void
    {
        self::create('operation_search_index', static function (Blueprint $table): void {
            $table->id();
            $table->string('type', 20)->default('operation');
            $table->string('coding_project_id')->nullable()->index();
            $table->string('operation_id')->unique();
            $table->string('package_name')->nullable();
            $table->string('summary', 500)->nullable();
            $table->string('method', 10)->nullable();
            $table->string('path', 1000)->nullable();
            $table->text('searchable_text');
            $table->json('param_schema')->nullable();
            $table->text('prompt_content')->nullable();
            $table->timestamps();
        });
    }

    private static function create(string $name, \Closure $columns): void
    {
        Schema::create($name, $columns);
    }
}
