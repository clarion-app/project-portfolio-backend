<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Describe\DescribeLimits;
use ClarionApp\ProjectPortfolio\Jobs\DescribeProjectJob;
use ClarionApp\ProjectPortfolio\Jobs\TestAnalysisModelJob;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only place that queues the package's model work: the links of a
 * run of descriptions and change notes (`DescribeProjectJob`) and a user's
 * Test of a server and model (`TestAnalysisModelJob`). Every decision is made under a row lock
 * and every job is queued only once that decision commits.
 */
class AnalysisDispatcher
{
    public const TEST_IN_PROGRESS = 'test_in_progress';

    public const TEST_IN_PROGRESS_MESSAGE = 'A test you started is still running. Wait for its result.';

    /** What startRun() did, in the order its refusals are decided. */
    public const QUEUED = 'queued';

    public const NO_MODEL = 'no_model';

    public const LIMITS_ZERO = 'limits_zero';

    public const BACKOFF = 'backoff';

    public const BUSY = 'busy';

    public const DAILY_LIMIT = 'daily_limit';

    public const NOTHING = 'nothing';

    /** Why a run ended (the lane's `run_end_reason`). */
    public const END_NOTHING = 'nothing';

    public const END_PER_RUN_LIMIT = 'per_run_limit';

    public const END_DAILY_LIMIT = 'daily_limit';

    public const END_NO_MODEL = 'no_model';

    public const END_SERVER_GONE = 'server_gone';

    public const END_SERVER_FAILED = 'server_failed';

    public const END_SAVE_FAILED = 'save_failed';

    public const END_LAPSED = 'lapsed';

    public function __construct(private readonly ?AnalysisModel $analysisModel = null) {}

    /**
     * The scheduled sweep's one decision: start a run of model work
     * (descriptions and change notes) on this node, or say why not. Under
     * the lane lock, refused in this order: the setting is not ready
     * (`no_model`), a limit is 0 (`limits_zero`), the node is backing off
     * after a server failure (`backoff`), the current run is still going
     * (`busy`), the daily count is reached (`daily_limit`), no work of
     * either kind is eligible (`nothing`). Otherwise a run that never ended (its job was lost or
     * its worker died) is ended as `lapsed`, a new run starts, and its
     * first job is queued after the commit (`queued`).
     */
    public function startRun(string $nodeId, CarbonInterface $now): string
    {
        return DescribeLane::decide($nodeId, function (DescribeLane $lane) use ($nodeId, $now): string {

            if (! $this->analysisModel()->current($nodeId)->isReady()) {
                return self::NO_MODEL;
            }

            if (DescribeLimits::anyZero()) {
                return self::LIMITS_ZERO;
            }

            if ($lane->backoff_until !== null && $lane->backoff_until->greaterThan($now)) {
                return self::BACKOFF;
            }

            if ($this->runGoing($lane, $now)) {
                return self::BUSY;
            }

            if (DescriptionRequest::countedInLastDay($nodeId, $now) >= DescribeLimits::daily()) {
                return self::DAILY_LIMIT;
            }

            $candidate = WorkQueue::firstCandidate(
                $nodeId,
                $now,
                static fn ($project, $row): bool => true,
            );
            if ($candidate === null) {
                return self::NOTHING;
            }

            if ($lane->run_id !== null && $lane->run_ended_at === null) {
                $lane->endRun(self::END_LAPSED, $now);
            }
            // A lapsed attempt is no longer the lane's: its late answer is
            // discarded by the writer's fence.
            $lane->clearAttempt();

            $lane->fill([
                'run_id'         => (string) Str::uuid(),
                'run_started_at' => $now,
                'run_budget'     => DescribeLimits::perRun(),
                'run_sent'       => 0,
                'run_skip_users' => [],
                'run_ended_at'   => null,
                'run_end_reason' => null,
            ]);
            $this->queueNext($lane, $now);
            $lane->save();

            return self::QUEUED;
        });
    }

    /**
     * Continue the run after a recorded attempt, or end it. Called only by
     * `DescriptionWriter::record()` and `NoteWriter::record()`, inside their
     * transaction, with the lane
     * it already holds locked: so the next token is on the lane before the
     * attempt is released, and no sweep can see the run as lapsed between
     * links. The next job is queued only once that transaction commits.
     *
     * @return bool whether the run continues
     */
    public function continueRun(DescribeLane $lockedLane, CarbonInterface $now): bool
    {
        if ($lockedLane->run_id === null || $lockedLane->run_ended_at !== null) {
            return false;
        }

        if ((int) $lockedLane->run_sent >= (int) $lockedLane->run_budget) {
            $lockedLane->endRun(self::END_PER_RUN_LIMIT, $now);
            $lockedLane->save();

            return false;
        }

        $this->queueNext($lockedLane, $now);
        $lockedLane->save();

        return true;
    }

    /**
     * The current run is still going: not ended, and either its queued job
     * is not yet lost or its attempt is within its lease.
     */
    private function runGoing(DescribeLane $lane, CarbonInterface $now): bool
    {
        if ($lane->run_id === null || $lane->run_ended_at !== null) {
            return false;
        }

        $pending = (int) config('project-portfolio.queued_pending_seconds', 900);
        $queued = $lane->queued_token !== null
            && $lane->queued_at !== null
            && $lane->queued_at->greaterThan($now->copy()->subSeconds($pending));

        return $queued || $lane->attemptLive($now);
    }

    /** A fresh token on the lane, and its job queued after the commit. */
    private function queueNext(DescribeLane $lane, CarbonInterface $now): void
    {
        $lane->queued_token = (string) Str::uuid();
        $lane->queued_at = $now;

        DescribeProjectJob::dispatch((string) $lane->node_id, (string) $lane->run_id, (string) $lane->queued_token)
            ->afterCommit();
    }

    private function analysisModel(): AnalysisModel
    {
        return $this->analysisModel ?? app(AnalysisModel::class);
    }

    /**
     * Queue a test of an already checked server and model for the user on
     * this node. While a test of theirs is in progress the answer is null
     * (409). Otherwise the user's one row becomes a fresh queued test with
     * a new token, and its job is queued after the commit.
     *
     * The user's first test inserts the row in a statement of its own. An
     * existing row is only ever locked with `select … for update` inside
     * the deciding transaction: an insert-or-ignore there would take a
     * shared lock on the existing row and keep it until commit, and two
     * requests that each hold that shared lock and wait for the exclusive
     * one deadlock on MariaDB.
     */
    public function requestTest(string $nodeId, string $userId, string $serverId, string $model, CarbonInterface $now): ?ModelTest
    {
        $fresh = static fn (): array => [
            'server_id'   => $serverId,
            'model'       => $model,
            'state'       => ModelTest::QUEUED,
            'token'       => (string) Str::uuid(),
            'queued_at'   => $now,
            'started_at'  => null,
            'finished_at' => null,
            'reason'      => null,
        ];
        $mine = static fn () => ModelTest::query()->where('node_id', $nodeId)->where('user_id', $userId);

        if (! $mine()->exists()) {
            $inserted = DB::table('project_portfolio_model_tests')->insertOrIgnore([
                'id'         => (string) Str::uuid(),
                'node_id'    => $nodeId,
                'user_id'    => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ] + $fresh());

            if ($inserted === 1) {
                /** @var ModelTest $test */
                $test = $mine()->firstOrFail();
                TestAnalysisModelJob::dispatch((string) $test->id, (string) $test->token)->afterCommit();

                return $test;
            }
            // Another request created it just now; it is decided below.
        }

        return DB::transaction(function () use ($mine, $fresh, $now): ?ModelTest {
            /** @var ModelTest $test */
            $test = $mine()->lockForUpdate()->firstOrFail();

            if ($test->inProgress($now)) {
                return null;
            }

            $test->fill($fresh());
            $test->save();

            TestAnalysisModelJob::dispatch((string) $test->id, (string) $test->token)->afterCommit();

            return $test;
        });
    }
}
