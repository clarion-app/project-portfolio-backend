<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;

/**
 * What one description attempt came to, for `DescriptionWriter::record()`:
 *
 * - answered: the model's raw answer and the fingerprint of the material
 *   that was sent (the answer is cleaned by the writer);
 * - failed: the model request failed with llm-client's kind and sentence;
 * - refused: the material could not be read (a check code, or
 *   `directory_missing`), so nothing was sent;
 * - nothing: the project has nothing to describe (empty listing), so
 *   nothing was sent.
 */
final class DescribeOutcome
{
    public const ANSWERED = 'answered';

    public const FAILED = 'failed';

    public const REFUSED = 'refused';

    public const NOTHING = 'nothing';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $answer = null,
        public readonly ?string $fingerprint = null,
        public readonly ?OneShotFailureKind $failureKind = null,
        public readonly ?string $message = null,
    ) {}

    public static function answered(string $answer, string $fingerprint): self
    {
        return new self(self::ANSWERED, answer: $answer, fingerprint: $fingerprint);
    }

    public static function failed(OneShotFailureKind $kind, string $message): self
    {
        return new self(self::FAILED, failureKind: $kind, message: $message);
    }

    public static function refused(string $message): self
    {
        return new self(self::REFUSED, message: $message);
    }

    public static function nothing(): self
    {
        return new self(self::NOTHING);
    }

    /** The outcome of the one model request made with material whose fingerprint is $fingerprint. */
    public static function fromResult(OneShotResult $result, string $fingerprint): self
    {
        if ($result->succeeded()) {
            return self::answered((string) $result->text, $fingerprint);
        }

        return self::failed(
            $result->failureKind ?? OneShotFailureKind::Failed,
            (string) $result->reason,
        );
    }

    /** The outcome of the material read when no request is made. */
    public static function fromMaterial(MaterialOutcome $material): self
    {
        return $material->kind === MaterialOutcome::NOTHING
            ? self::nothing()
            : self::refused((string) $material->message);
    }
}
