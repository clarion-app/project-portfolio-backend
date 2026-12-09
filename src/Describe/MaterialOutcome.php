<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\ProjectPortfolio\Scan\CheckErrors;

/**
 * The result of reading a project's material: ready (with the material),
 * nothing to describe (the top-level listing is empty), or refused (a
 * gate failed or the directory is gone; `code` is a `CheckErrors` code or
 * `directory_missing`, `message` its fixed sentence).
 */
final class MaterialOutcome
{
    public const READY = 'ready';

    public const NOTHING = 'nothing';

    public const REFUSED = 'refused';

    /** The code for a project directory that no longer exists. */
    public const DIRECTORY_MISSING = 'directory_missing';

    /** The sentence for DIRECTORY_MISSING (the scan has none: it marks the project missing). */
    public const DIRECTORY_MISSING_SENTENCE = 'The project directory could not be found.';

    private function __construct(
        public readonly string $kind,
        public readonly ?Material $material,
        public readonly ?string $code,
        public readonly ?string $message,
    ) {}

    public static function ready(Material $material): self
    {
        return new self(self::READY, $material, null, null);
    }

    public static function nothing(): self
    {
        return new self(self::NOTHING, null, null, null);
    }

    public static function refused(string $code): self
    {
        $message = $code === self::DIRECTORY_MISSING
            ? self::DIRECTORY_MISSING_SENTENCE
            : CheckErrors::sentence($code);

        return new self(self::REFUSED, null, $code, $message);
    }
}
