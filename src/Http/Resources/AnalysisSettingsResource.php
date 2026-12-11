<?php

namespace ClarionApp\ProjectPortfolio\Http\Resources;

use ClarionApp\ProjectPortfolio\Analysis\AnalysisModel;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModelState;
use ClarionApp\ProjectPortfolio\Analysis\ModelCatalog;
use ClarionApp\ProjectPortfolio\Analysis\SettingRefusal;
use ClarionApp\ProjectPortfolio\Models\AnalysisSetting;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;

/**
 * The body of GET, PUT and DELETE
 * `settings/analysis-model` for this node. Servers carry only their id,
 * name and model names; no address or key is ever read. Building it writes
 * nothing.
 */
final class AnalysisSettingsResource
{
    public const NO_SERVERS = 'No model server is registered with the assistant on this node. Registering one, for example a hosted OpenAI-compatible server, is a setup step done on the node in the assistant\'s model server settings. Then refresh its model list and come back here.';

    public const UNAVAILABLE = 'The assistant is not installed on this node, so no analysis model can be chosen here.';

    /** @return array<string, mixed> exactly the API's keys */
    public static function for(?string $nodeId): array
    {
        $catalog = app(ModelCatalog::class);
        $available = $catalog->available();

        $servers = $available
            ? array_map(static fn (array $server): array => [
                'id'     => $server['id'],
                'name'   => $server['name'],
                'models' => $catalog->models($server['id']),
            ], $catalog->servers())
            : [];

        $settings = NodeSettings::current();

        return [
            'available'      => $available,
            'setting'        => ($available && $nodeId !== null) ? self::setting($nodeId) : null,
            'servers'        => $servers,
            'limits'         => [
                'per_run' => $settings->requestsPerRun,
                'per_day' => $settings->requestsPerDay,
            ],
            'setup_sentence' => match (true) {
                ! $available     => self::UNAVAILABLE,
                $nodeId === null => SettingRefusal::NodeNotConfigured->message(),
                $servers === []  => self::NO_SERVERS,
                default          => null,
            },
        ];
    }

    /** @return array<string, mixed>|null the current choice, or null when there is none */
    private static function setting(string $nodeId): ?array
    {
        $state = app(AnalysisModel::class)->current($nodeId);
        if ($state->kind !== AnalysisModelState::READY && $state->kind !== AnalysisModelState::SERVER_GONE) {
            return null;
        }

        $changedAt = AnalysisSetting::query()->where('node_id', $nodeId)->first()?->changed_at;
        $ready = $state->kind === AnalysisModelState::READY;

        return [
            'server_id'     => $state->serverId,
            'server_name'   => $ready ? $state->serverName : null,
            'model'         => $state->model,
            'changed_at'    => $changedAt?->toIso8601String(),
            'server_exists' => $ready,
            'model_listed'  => $ready && $state->modelListed,
        ];
    }
}
