<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use ClarionApp\ProjectPortfolio\Models\AnalysisSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The node's analysis model choice: the one writer of the setting row. A
 * choice is checked in the fixed refusal order before it is stored; a save
 * or a clear stamps `changed_at`. Neither touches the run lane, the
 * description ledger, a test or any project.
 */
class AnalysisSettings
{
    public const MODEL_MAX_CHARACTERS = 255;

    public function __construct(private readonly ModelCatalog $catalog) {}

    /**
     * The first rule the choice breaks, in the fixed refusal order, or null
     * when it may be saved or tested. The values are the request's raw
     * input, so anything that is not a string is `invalid`.
     */
    public function refusal(?string $nodeId, mixed $serverId, mixed $model): ?SettingRefusal
    {
        if (! $this->catalog->available()) {
            return SettingRefusal::AssistantUnavailable;
        }

        if ($nodeId === null) {
            return SettingRefusal::NodeNotConfigured;
        }

        if (! is_string($serverId) || ! Str::isUuid($serverId) || ! is_string($model)) {
            return SettingRefusal::Invalid;
        }

        $model = self::trimmedModel($model);
        if ($model === '' || ! mb_check_encoding($model, 'UTF-8') || self::hasControlCharacter($model)) {
            return SettingRefusal::Invalid;
        }

        if ($this->catalog->serverName($serverId) === null) {
            return SettingRefusal::UnknownServer;
        }

        if (mb_strlen($model, 'UTF-8') > self::MODEL_MAX_CHARACTERS) {
            return SettingRefusal::ModelTooLong;
        }

        if (! $this->catalog->isListed($serverId, $model)) {
            return SettingRefusal::ModelNotListed;
        }

        return null;
    }

    /** Store the choice for this node, or return why it is refused. */
    public function save(?string $nodeId, mixed $serverId, mixed $model): ?SettingRefusal
    {
        $refusal = $this->refusal($nodeId, $serverId, $model);
        if ($refusal !== null) {
            return $refusal;
        }

        $this->write((string) $nodeId, (string) $serverId, self::trimmedModel((string) $model));

        return null;
    }

    /** Leave this node with no choice; the row is kept with the time of the change. */
    public function clear(string $nodeId): void
    {
        $this->write($nodeId, null, null);
    }

    /** The model name as it is checked, stored and tested. */
    public static function trimmedModel(string $model): string
    {
        return trim($model);
    }

    private function write(string $nodeId, ?string $serverId, ?string $model): void
    {
        // One statement, so two saves racing on a node without a row yet
        // cannot both try to insert it. The model is already checked to be
        // at most 255 characters with no control character.
        AnalysisSetting::query()->upsert(
            [[
                'node_id'    => $nodeId,
                'server_id'  => $serverId,
                'model'      => $model,
                'changed_at' => Carbon::now(),
            ]],
            ['node_id'],
            ['server_id', 'model', 'changed_at'],
        );
    }

    /** C0, DEL or C1 anywhere in the name. */
    private static function hasControlCharacter(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $value) === 1;
    }
}
