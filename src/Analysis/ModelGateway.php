<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Throwable;

/**
 * The package's one call into a model: llm-client's one-shot request to
 * exactly the named server and model, under the package's usage source.
 * Never throws.
 */
class ModelGateway
{
    public const SOURCE = 'project-portfolio';

    public const UNAVAILABLE = 'The model request could not be completed.';

    public function ask(string $userId, string $serverId, string $model, string $instructions, string $text): OneShotResult
    {
        if (! app()->bound(OneShotModelRequests::class)) {
            return OneShotResult::failed(OneShotFailureKind::Failed, self::UNAVAILABLE);
        }

        try {
            return app(OneShotModelRequests::class)->ask(
                new OneShotRequest($userId, self::SOURCE, $serverId, $model, $instructions, $text)
            );
        } catch (Throwable) {
            return OneShotResult::failed(OneShotFailureKind::Failed, self::UNAVAILABLE);
        }
    }
}
