<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Git pull: the per-node pull columns on the location row.
 *
 * - The per-project switch (on for every existing row).
 * - The schedule: the next due time and a pending Pull now request.
 * - The one queued job (its token and when it was queued).
 * - The running attempt: its id, start, lease, phase, and the head and
 *   target of an update (kept while an interrupted update is examined).
 * - The last result: code, sentence, time, commits pulled, ahead and
 *   behind after the last successful fetch, the consecutive back-off
 *   failures and the key of the remote they were counted against.
 * - The interrupted mark.
 *
 * Nothing here is bridged: the location row is per-node working data,
 * removed with the row.
 *
 * Additive and idempotent: each column is guarded by hasColumn and the
 * index by a look at the table's indexes, so running it twice changes
 * nothing. down() drops exactly these columns and the index.
 *
 * tests/TestCase.php::declarePortfolioTables() declares the same columns
 * and index for the SQLite fast suite and must stay identical, column for
 * column.
 */
return new class extends Migration
{
    private const TABLE = 'project_portfolio_locations';

    private const INDEX = 'project_portfolio_locations_pull_due';

    /** @var list<string> */
    private const COLUMNS = [
        'pull_enabled',
        'pull_next_at',
        'pull_requested_at',
        'pull_queued_token',
        'pull_queued_at',
        'pull_attempt_id',
        'pull_started_at',
        'pull_until',
        'pull_phase',
        'pull_update_from',
        'pull_update_to',
        'pull_result',
        'pull_message',
        'pull_result_at',
        'pull_commits',
        'pull_ahead',
        'pull_behind',
        'pull_fetched_at',
        'pull_failures',
        'pull_remote_key',
        'pull_interrupted_at',
    ];

    public function up(): void
    {
        $definitions = [
            'pull_enabled'        => fn (Blueprint $t) => $t->boolean('pull_enabled')->default(true),
            'pull_next_at'        => fn (Blueprint $t) => $t->dateTime('pull_next_at')->nullable(),
            'pull_requested_at'   => fn (Blueprint $t) => $t->dateTime('pull_requested_at')->nullable(),
            'pull_queued_token'   => fn (Blueprint $t) => $t->char('pull_queued_token', 36)->nullable(),
            'pull_queued_at'      => fn (Blueprint $t) => $t->dateTime('pull_queued_at')->nullable(),
            'pull_attempt_id'     => fn (Blueprint $t) => $t->char('pull_attempt_id', 36)->nullable(),
            'pull_started_at'     => fn (Blueprint $t) => $t->dateTime('pull_started_at')->nullable(),
            'pull_until'          => fn (Blueprint $t) => $t->dateTime('pull_until')->nullable(),
            'pull_phase'          => fn (Blueprint $t) => $t->string('pull_phase', 16)->nullable(),
            'pull_update_from'    => fn (Blueprint $t) => $t->string('pull_update_from', 64)->nullable(),
            'pull_update_to'      => fn (Blueprint $t) => $t->string('pull_update_to', 64)->nullable(),
            'pull_result'         => fn (Blueprint $t) => $t->string('pull_result', 32)->nullable(),
            'pull_message'        => fn (Blueprint $t) => $t->string('pull_message', 255)->nullable(),
            'pull_result_at'      => fn (Blueprint $t) => $t->dateTime('pull_result_at')->nullable(),
            'pull_commits'        => fn (Blueprint $t) => $t->unsignedInteger('pull_commits')->nullable(),
            'pull_ahead'          => fn (Blueprint $t) => $t->unsignedInteger('pull_ahead')->nullable(),
            'pull_behind'         => fn (Blueprint $t) => $t->unsignedInteger('pull_behind')->nullable(),
            'pull_fetched_at'     => fn (Blueprint $t) => $t->dateTime('pull_fetched_at')->nullable(),
            'pull_failures'       => fn (Blueprint $t) => $t->unsignedInteger('pull_failures')->default(0),
            'pull_remote_key'     => fn (Blueprint $t) => $t->char('pull_remote_key', 64)->nullable(),
            'pull_interrupted_at' => fn (Blueprint $t) => $t->dateTime('pull_interrupted_at')->nullable(),
        ];

        $missing = array_filter(
            $definitions,
            static fn (string $name): bool => ! Schema::hasColumn(self::TABLE, $name),
            ARRAY_FILTER_USE_KEY,
        );

        if ($missing !== []) {
            Schema::table(self::TABLE, function (Blueprint $blueprint) use ($missing) {
                foreach ($missing as $define) {
                    $define($blueprint);
                }
            });
        }

        if (! $this->hasIndex()) {
            Schema::table(self::TABLE, function (Blueprint $blueprint) {
                $blueprint->index(['node_id', 'pull_next_at'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex()) {
            Schema::table(self::TABLE, function (Blueprint $blueprint) {
                $blueprint->dropIndex(self::INDEX);
            });
        }

        $present = array_values(array_filter(
            self::COLUMNS,
            static fn (string $name): bool => Schema::hasColumn(self::TABLE, $name),
        ));

        if ($present !== []) {
            Schema::table(self::TABLE, function (Blueprint $blueprint) use ($present) {
                $blueprint->dropColumn($present);
            });
        }
    }

    private function hasIndex(): bool
    {
        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if (($index['name'] ?? null) === self::INDEX) {
                return true;
            }
        }

        return false;
    }
};
