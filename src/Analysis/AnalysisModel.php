<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use ClarionApp\ProjectPortfolio\Models\AnalysisSetting;

/**
 * Decides the state of a node's analysis model setting for every reader:
 * unavailable (no one-shot model service), unset, server gone (trashed or
 * absent; the choice is kept), or ready under the server's current name.
 */
class AnalysisModel
{
    public function __construct(private readonly ModelCatalog $catalog) {}

    public function current(string $nodeId): AnalysisModelState
    {
        if (! $this->catalog->available()) {
            return AnalysisModelState::unavailable();
        }

        $setting = AnalysisSetting::query()->where('node_id', $nodeId)->first();
        $serverId = $setting?->server_id;
        $model = $setting?->model;

        if ($serverId === null || $serverId === '' || $model === null || $model === '') {
            return AnalysisModelState::unset();
        }

        $serverId = (string) $serverId;
        $model = (string) $model;

        $serverName = $this->catalog->serverName($serverId);
        if ($serverName === null) {
            return AnalysisModelState::serverGone($serverId, $model);
        }

        return AnalysisModelState::ready($serverId, $serverName, $model, $this->catalog->isListed($serverId, $model));
    }
}
