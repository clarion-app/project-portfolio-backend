<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;

/**
 * What one change-note attempt came to, for `NoteWriter::record()`:
 *
 * - answered: the model's raw answer and the material that was sent
 *   (the writer cleans the answer; the material carries the gathered
 *   state that becomes the starting point);
 * - failed: the model request failed with llm-client's kind and sentence;
 * - refused: the material could not be read, so nothing was sent;
 * - nothing: the project looks like its starting point, nothing was sent;
 * - rebase: the current state becomes the starting point, nothing was sent.
 */
final class NoteOutcome
{
    public const ANSWERED = 'answered';

    public const FAILED = 'failed';

    public const REFUSED = 'refused';

    public const NOTHING = 'nothing';

    public const REBASE = 'rebase';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $answer = null,
        public readonly ?NoteMaterial $material = null,
        public readonly ?NoteBase $base = null,
        public readonly ?OneShotFailureKind $failureKind = null,
        public readonly ?string $message = null,
    ) {}

    public static function answered(string $answer, NoteMaterial $material): self
    {
        return new self(self::ANSWERED, answer: $answer, material: $material, base: $material->gathered);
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

    public static function rebase(NoteBase $base): self
    {
        return new self(self::REBASE, base: $base);
    }

    /** The outcome of the one model request made with $material. */
    public static function fromResult(OneShotResult $result, NoteMaterial $material): self
    {
        if ($result->succeeded()) {
            return self::answered((string) $result->text, $material);
        }

        return self::failed($result->failureKind ?? OneShotFailureKind::Failed, (string) $result->reason);
    }

    /** The outcome of a material read that sends nothing. */
    public static function fromMaterial(NoteMaterialOutcome $material): self
    {
        return match ($material->kind) {
            NoteMaterialOutcome::NOTHING => self::nothing(),
            NoteMaterialOutcome::REBASE  => self::rebase($material->base),
            default                      => self::refused((string) $material->message),
        };
    }
}
