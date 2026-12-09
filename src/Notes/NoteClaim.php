<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonInterface;

/**
 * One claimed change-note attempt: which run and attempt it is, the project
 * and its owner, the server and model read from the node's setting at claim
 * time, and what the starting point was then (its fingerprint and when it
 * was set) together with the latest note's `written_at`. The writer
 * discards an answer whose starting point has changed since.
 */
final class NoteClaim
{
    public function __construct(
        public readonly string $nodeId,
        public readonly string $runId,
        public readonly string $attemptId,
        public readonly string $projectId,
        public readonly string $ownerId,
        public readonly string $serverId,
        public readonly string $model,
        public readonly string $baseFingerprint,
        public readonly ?CarbonInterface $baseAt,
        public readonly ?CarbonInterface $latestNoteAt,
    ) {}
}
