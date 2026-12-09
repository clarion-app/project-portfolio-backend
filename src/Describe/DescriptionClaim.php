<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use Carbon\CarbonInterface;

/**
 * One claimed description attempt: which run and attempt it is, the project
 * and its owner, the server and model read from the node's setting at claim
 * time, and the project's `description_at` as it was then (a description
 * written since is never replaced by this attempt's answer).
 */
final class DescriptionClaim
{
    public function __construct(
        public readonly string $nodeId,
        public readonly string $runId,
        public readonly string $attemptId,
        public readonly string $projectId,
        public readonly string $ownerId,
        public readonly string $serverId,
        public readonly string $model,
        public readonly ?CarbonInterface $descriptionAtAtClaim,
    ) {}
}
