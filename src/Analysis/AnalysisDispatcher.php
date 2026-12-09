<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Jobs\TestAnalysisModelJob;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only place that queues the package's model work. For now: a user's
 * Test of a server and model.
 */
class AnalysisDispatcher
{
    public const TEST_IN_PROGRESS = 'test_in_progress';

    public const TEST_IN_PROGRESS_MESSAGE = 'A test you started is still running. Wait for its result.';

    /**
     * Queue a test of an already checked server and model for the user on
     * this node. The user's one row is created if absent, then locked; while
     * a test of theirs is in progress the answer is null (409). Otherwise
     * the row is overwritten as a fresh queued test with a new token, and
     * its job is queued after the commit.
     */
    public function requestTest(string $nodeId, string $userId, string $serverId, string $model, CarbonInterface $now): ?ModelTest
    {
        return DB::transaction(function () use ($nodeId, $userId, $serverId, $model, $now): ?ModelTest {
            $fresh = [
                'server_id'   => $serverId,
                'model'       => $model,
                'state'       => ModelTest::QUEUED,
                'token'       => (string) Str::uuid(),
                'queued_at'   => $now,
                'started_at'  => null,
                'finished_at' => null,
                'reason'      => null,
            ];

            $inserted = DB::table('project_portfolio_model_tests')->insertOrIgnore([
                'id'         => (string) Str::uuid(),
                'node_id'    => $nodeId,
                'user_id'    => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ] + $fresh);

            /** @var ModelTest $test */
            $test = ModelTest::query()
                ->where('node_id', $nodeId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($inserted === 0) {
                if ($test->inProgress($now)) {
                    return null;
                }

                $test->fill($fresh);
                $test->save();
            }

            TestAnalysisModelJob::dispatch((string) $test->id, (string) $test->token)->afterCommit();

            return $test;
        });
    }
}
