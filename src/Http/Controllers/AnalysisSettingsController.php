<?php

namespace ClarionApp\ProjectPortfolio\Http\Controllers;

use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisSettings;
use ClarionApp\ProjectPortfolio\Analysis\SettingRefusal;
use ClarionApp\ProjectPortfolio\Http\Requests\AnalysisModelRequest;
use ClarionApp\ProjectPortfolio\Http\Resources\AnalysisSettingsResource;
use ClarionApp\ProjectPortfolio\Http\Resources\ModelTestResource;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * This node's analysis model setting (any signed-in user
 * sees and changes the node's one choice) and the asynchronous Test of a
 * server and model (each user's own). A save or a test never touches the
 * run lane, the description ledger or any project; only the Test queues
 * anything, through the dispatcher.
 */
class AnalysisSettingsController
{
    public function __construct(
        private readonly AnalysisSettings $settings,
        private readonly AnalysisDispatcher $dispatcher,
    ) {}

    /**
     * Show this node's analysis model setting for the owner.
     *
     * Show this node's analysis model setting, the servers and models to choose from, and the limits.
     */
    public function show(): JsonResponse
    {
        return response()->json(AnalysisSettingsResource::for(NodeIdentity::current()));
    }

    /**
     * Choose the model server and model that write project descriptions and change notes on this node.
     *
     * Choose this node's analysis model server and model.
     */
    public function update(AnalysisModelRequest $request): JsonResponse
    {
        $nodeId = NodeIdentity::current();
        $refusal = $this->settings->save($nodeId, $request->serverId(), $request->requestedModel());

        if ($refusal !== null) {
            return self::refusal($refusal);
        }

        return response()->json(AnalysisSettingsResource::for($nodeId));
    }

    /**
     * Clear this node's analysis model setting for the owner.
     *
     * Clear this node's analysis model setting.
     */
    public function clear(): JsonResponse
    {
        $nodeId = NodeIdentity::current();
        if ($nodeId === null) {
            return self::refusal(SettingRefusal::NodeNotConfigured);
        }

        $this->settings->clear($nodeId);

        return response()->json(AnalysisSettingsResource::for($nodeId));
    }

    /**
     * Start a test of the chosen analysis model.
     *
     * Test a server and model with one small request containing no project material.
     */
    public function test(AnalysisModelRequest $request): JsonResponse
    {
        $nodeId = NodeIdentity::current();
        $serverId = $request->serverId();
        $model = $request->requestedModel();

        $refusal = $this->settings->refusal($nodeId, $serverId, $model);
        if ($refusal !== null) {
            return self::refusal($refusal);
        }

        $now = Carbon::now();
        $test = $this->dispatcher->requestTest(
            (string) $nodeId,
            (string) $request->user()->id,
            (string) $serverId,
            AnalysisSettings::trimmedModel((string) $model),
            $now,
        );

        if ($test === null) {
            return response()->json([
                'reason'  => AnalysisDispatcher::TEST_IN_PROGRESS,
                'message' => AnalysisDispatcher::TEST_IN_PROGRESS_MESSAGE,
            ], 409);
        }

        return response()->json(ModelTestResource::for($test, $now), 202);
    }

    /**
     * Show the result of the latest analysis model test.
     *
     * Show the signed-in user's latest test on this node.
     */
    public function testResult(Request $request): JsonResponse
    {
        $nodeId = NodeIdentity::current();
        $test = $nodeId === null ? null : ModelTest::query()
            ->where('node_id', $nodeId)
            ->where('user_id', (string) $request->user()->id)
            ->first();

        if ($test === null) {
            // The JSON null itself: response()->json(null) would send {}.
            return new JsonResponse('null', 200, [], 0, true);
        }

        return response()->json(ModelTestResource::for($test, Carbon::now()));
    }

    private static function refusal(SettingRefusal $refusal): JsonResponse
    {
        return response()->json($refusal->body(), 422);
    }
}
