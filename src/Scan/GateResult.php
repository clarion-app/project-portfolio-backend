<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;

/**
 * The outcome of a project's gates (ProjectGates::open()).
 *
 * When ok: the verified real path, the kind, for a git project the verified
 * repository, a git runner and the check's monotonic deadline, which every
 * later git or file step must respect. When not ok: the code, a CheckErrors
 * code or `missing` when the directory no longer exists.
 */
final class GateResult
{
    public const MISSING = 'missing';

    private function __construct(
        public readonly bool $ok,
        public readonly ?string $code,
        public readonly ?string $path,
        public readonly ?string $kind,
        public readonly ?GitRepository $repository,
        public readonly ?GitRunner $runner,
        public readonly float $deadline,
    ) {}

    public static function open(string $path, string $kind, ?GitRepository $repository, GitRunner $runner, float $deadline): self
    {
        return new self(true, null, $path, $kind, $repository, $runner, $deadline);
    }

    public static function refused(string $code): self
    {
        return new self(false, $code, null, null, null, null, 0.0);
    }

    public static function missing(): self
    {
        return self::refused(self::MISSING);
    }

    public function isMissing(): bool
    {
        return $this->code === self::MISSING;
    }
}
