<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

/**
 * The node's analysis model setting as every reader sees it: unavailable
 * (no one-shot model service), unset, server gone, or ready.
 */
final class AnalysisModelState
{
    public const UNAVAILABLE = 'unavailable';
    public const UNSET = 'unset';
    public const SERVER_GONE = 'server_gone';
    public const READY = 'ready';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $serverId = null,
        public readonly ?string $serverName = null,
        public readonly ?string $model = null,
        public readonly bool $modelListed = false,
    ) {}

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE);
    }

    public static function unset(): self
    {
        return new self(self::UNSET);
    }

    public static function serverGone(string $serverId, ?string $model): self
    {
        return new self(self::SERVER_GONE, $serverId, null, $model);
    }

    public static function ready(string $serverId, string $serverName, string $model, bool $modelListed): self
    {
        return new self(self::READY, $serverId, $serverName, $model, $modelListed);
    }

    public function isReady(): bool
    {
        return $this->kind === self::READY;
    }
}
