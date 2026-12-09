<?php

namespace ClarionApp\ProjectPortfolio\Console;

use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Notes\ChangeNotes;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `project-portfolio:describe`: the scheduled describe sweep.
 *
 * With no node id it does nothing. Otherwise it deletes this node's ledger
 * rows older than 48 hours (at most 500 per run), marks deleted on this
 * node the change notes of removed projects (at most 500, nothing
 * published), deletes this node's starting listings whose location row
 * is gone (at most 500), asks the dispatcher to
 * start a run, and prints the dispatcher's answer (`queued`, `no_model`,
 * `limits_zero`, `backoff`, `busy`, `daily_limit` or `nothing`) as its one
 * line of output. It reads no project directory, starts no git and makes
 * no model request. Any failure is logged by its class name only; the
 * command always exits 0.
 */
class DescribeProjectsCommand extends Command
{
    private const PRUNE_AFTER_HOURS = 48;

    private const PRUNE_BATCH = 500;

    protected $signature = 'project-portfolio:describe';

    protected $description = 'Start a run of project descriptions on this node (the scheduled sweep)';

    public function handle(AnalysisDispatcher $dispatcher): int
    {
        $nodeId = NodeIdentity::current();
        if ($nodeId === null) {
            return self::SUCCESS;
        }

        $now = Carbon::now();

        try {
            $this->prune($nodeId, $now);
        } catch (Throwable $e) {
            self::log($e);
        }

        try {
            ChangeNotes::pruneTrashed($now);
        } catch (Throwable $e) {
            self::log($e);
        }

        try {
            ChangeNotes::pruneListings($nodeId);
        } catch (Throwable $e) {
            self::log($e);
        }

        try {
            $this->line($dispatcher->startRun($nodeId, $now));
        } catch (Throwable $e) {
            self::log($e);
        }

        return self::SUCCESS;
    }

    /** Delete this node's oldest ledger rows past the window, one batch. */
    private function prune(string $nodeId, Carbon $now): void
    {
        $ids = DescriptionRequest::query()
            ->where('node_id', $nodeId)
            ->where('counted_at', '<', $now->copy()->subHours(self::PRUNE_AFTER_HOURS))
            ->orderBy('counted_at')
            ->limit(self::PRUNE_BATCH)
            ->pluck('id')
            ->all();

        if ($ids !== []) {
            DescriptionRequest::query()->whereIn('id', $ids)->delete();
        }
    }

    private static function log(Throwable $e): void
    {
        Log::warning('project-portfolio: the describe sweep failed', ['exception' => $e::class]);
    }
}
