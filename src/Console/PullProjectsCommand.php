<?php

namespace ClarionApp\ProjectPortfolio\Console;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Pull\PullDispatcher;
use ClarionApp\ProjectPortfolio\Pull\PullDue;
use ClarionApp\ProjectPortfolio\Pull\PullReasons;
use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `project-portfolio:pull`: the scheduled pull sweep. It decides and
 * queues only, in short single-row statements; it never starts git and
 * never reads a project directory. Pulls run in the queue worker.
 *
 * 1. No node id, or pulling switched off for the node: exit.
 * 2. A lapsed pull lease (the worker is gone): `interrupted` when the
 *    update had begun, `pull_failed` when it had not (but `interrupted`
 *    again, the mark and its from/to kept, while an earlier interrupted
 *    update is not yet found consistent).
 * 3. A token queued longer ago than `pull_queued_pending_seconds` is
 *    cleared (its job is lost; a late one finds no token and does nothing).
 * 4. Rows not yet given a pull time get one spread over the interval.
 * 5-6. The due rows (Pull now first, then the longest waiting), bounded by
 *    the per-run and in-flight limits, are queued through `PullDispatcher`.
 */
class PullProjectsCommand extends Command
{
    protected $signature = 'project-portfolio:pull';

    protected $description = 'Queue this node\'s due pulls (the scheduled pull sweep)';

    private const TABLE = 'project_portfolio_locations';

    private const SEED_PER_RUN = 500;

    public function handle(): int
    {
        $nodeId = NodeIdentity::current();
        if ($nodeId === null || ! PullSettings::nodeEnabled()) {
            return self::SUCCESS;
        }

        $this->endLapsedLeases($nodeId);
        $this->clearLostTokens($nodeId);
        $this->seed($nodeId);

        foreach ($this->candidates($nodeId) as $projectId) {
            PullDispatcher::queue($nodeId, $projectId);
        }

        return self::SUCCESS;
    }

    /** Step 2: each lapsed lease, ended by a compare-and-set on its attempt id. */
    private function endLapsedLeases(string $nodeId): void
    {
        $now = now();
        $lapsed = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->whereNotNull('pull_attempt_id')
            ->whereNotNull('pull_until')
            ->where('pull_until', '<', $now)
            ->get(['project_id', 'pull_attempt_id', 'pull_phase', 'pull_started_at', 'pull_interrupted_at']);

        foreach ($lapsed as $row) {
            $updating = $row->pull_phase === 'updating';
            // Before the update nothing of this attempt was written: an
            // earlier interrupted mark, not yet found consistent, stays
            // (with its from/to, which the check that may clear it needs)
            // and the result says interrupted again.
            $marked = $row->pull_interrupted_at !== null;
            $code = $updating || $marked ? 'interrupted' : 'pull_failed';
            $started = $row->pull_started_at !== null ? Carbon::parse($row->pull_started_at) : $now->copy();

            $update = [
                'pull_result'     => $code,
                'pull_message'    => TextCut::line(PullReasons::message($code), PullReasons::MESSAGE_MAX),
                'pull_result_at'  => $now,
                'pull_commits'    => null,
                'pull_attempt_id' => null,
                'pull_until'      => null,
                'pull_phase'      => null,
                'pull_failures'   => 0,
                'pull_next_at'    => $started->copy()->addMinutes(PullSettings::intervalMinutes()),
            ];
            if ($updating) {
                // The update had begun: from/to are kept for the check.
                $update['pull_interrupted_at'] = $now;
                $update['next_check_at'] = $now;
            }

            DB::table(self::TABLE)
                ->where('node_id', $nodeId)
                ->where('project_id', $row->project_id)
                ->where('pull_attempt_id', $row->pull_attempt_id)
                ->update($update);
        }
    }

    /** Step 3: a token whose job was never taken is cleared (a Pull now request stays). */
    private function clearLostTokens(string $nodeId): void
    {
        DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->whereNotNull('pull_queued_token')
            ->where('pull_queued_at', '<', now()->subSeconds(PullSettings::queuedPendingSeconds()))
            ->update([
                'pull_queued_token' => null,
                'pull_queued_at'    => null,
            ]);
    }

    /** Step 4: first pull times spread over the interval by the project id. */
    private function seed(string $nodeId): void
    {
        $now = now();
        $span = PullSettings::intervalMinutes() * 60;

        $ids = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->whereNull('pull_next_at')
            ->orderBy('project_id')
            ->limit(self::SEED_PER_RUN)
            ->pluck('project_id');

        foreach ($ids as $projectId) {
            DB::table(self::TABLE)
                ->where('node_id', $nodeId)
                ->where('project_id', $projectId)
                ->whereNull('pull_next_at')
                ->update(['pull_next_at' => $now->copy()->addSeconds(crc32((string) $projectId) % $span)]);
        }
    }

    /**
     * Steps 5-6: this node's rows of live, not paused, not missing git
     * projects held here (the record names this node and this row's
     * location), with pulling switched on, no queued token and no live
     * lease, that were asked to pull now or are due (`PullDue`, under the
     * interval in effect now). Pull now first, then
     * the longest waiting; at most `pull_per_run`, and never more than
     * `pull_in_flight` queued or running at once.
     *
     * @return list<string>
     */
    private function candidates(string $nodeId): array
    {
        $now = now();

        $inFlight = DB::table(self::TABLE)
            ->where('node_id', $nodeId)
            ->where(static fn ($q) => $q->whereNotNull('pull_queued_token')->orWhere('pull_until', '>=', $now))
            ->count();
        $limit = min(PullSettings::perRun(), PullSettings::inFlight() - $inFlight);
        if ($limit < 1) {
            return [];
        }

        $interval = PullSettings::intervalMinutes();
        $earliestStart = $now->copy()->subMinutes($interval);

        $chosen = [];
        $rows = DB::table(self::TABLE.' as l')
            ->join('project_portfolio_projects as p', static function ($join): void {
                $join->on('p.id', '=', 'l.project_id')->whereNull('p.deleted_at');
            })
            ->where('l.node_id', $nodeId)
            ->where('p.node_id', $nodeId)
            ->where('p.paused', false)
            ->where('p.missing', false)
            ->where('p.kind', 'git')
            ->where('l.pull_enabled', true)
            ->whereNull('l.pull_queued_token')
            ->where(static fn ($q) => $q->whereNull('l.pull_until')->orWhere('l.pull_until', '<', $now))
            // Asked to pull now, stamped due, or possibly due earlier under
            // the interval in effect (the shortest wait is one interval
            // from the last start); PullDue decides the last case below.
            ->where(static fn ($q) => $q->whereNotNull('l.pull_requested_at')
                ->orWhere('l.pull_next_at', '<=', $now)
                ->orWhere('l.pull_started_at', '<=', $earliestStart))
            ->orderByRaw('l.pull_requested_at IS NULL')
            ->orderBy('l.pull_next_at')
            ->orderBy('l.project_id')
            ->select(['l.project_id', 'l.path', 'p.location_key', 'l.pull_requested_at', 'l.pull_next_at', 'l.pull_started_at', 'l.pull_failures'])
            ->cursor();

        foreach ($rows as $row) {
            // Held here: the record names this node and this row's location.
            if ((string) $row->location_key !== LocationKey::for($nodeId, (string) $row->path)) {
                continue;
            }
            if ($row->pull_requested_at === null) {
                $due = PullDue::at($row->pull_next_at, $row->pull_started_at, (int) $row->pull_failures, $interval);
                if ($due === null || $due->greaterThan($now)) {
                    continue;
                }
            }
            $chosen[] = (string) $row->project_id;
            if (count($chosen) >= $limit) {
                break;
            }
        }

        return $chosen;
    }
}
