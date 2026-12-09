<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\ProjectPortfolio\Scan\CheckErrors;

/**
 * The result of reading a project's change-note material:
 *
 * - ready: the material, carrying the state it was read from;
 * - nothing: the project looks exactly like its starting point;
 * - rebase: the starting point cannot be compared with (the kind differs,
 *   or a plain directory's starting listing is missing or belongs to
 *   another state), so the current state becomes the starting point;
 * - refused: a gate or a required git step failed (`code` a `CheckErrors`
 *   code), or the directory is gone (`directory_missing`); `message` is
 *   the fixed sentence.
 */
final class NoteMaterialOutcome
{
    public const READY = 'ready';

    public const NOTHING = 'nothing';

    public const REBASE = 'rebase';

    public const REFUSED = 'refused';

    public const DIRECTORY_MISSING = 'directory_missing';

    private function __construct(
        public readonly string $kind,
        public readonly ?NoteMaterial $material = null,
        public readonly ?NoteBase $base = null,
        public readonly ?string $code = null,
        public readonly ?string $message = null,
    ) {}

    public static function ready(NoteMaterial $material): self
    {
        return new self(self::READY, material: $material, base: $material->gathered);
    }

    public static function nothing(): self
    {
        return new self(self::NOTHING);
    }

    public static function rebase(NoteBase $base): self
    {
        return new self(self::REBASE, base: $base);
    }

    public static function refused(string $code): self
    {
        $message = $code === self::DIRECTORY_MISSING
            ? NoteFailures::DIRECTORY_MISSING
            : CheckErrors::sentence($code);

        return new self(self::REFUSED, code: $code, message: $message);
    }
}
