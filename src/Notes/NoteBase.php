<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonImmutable;

/**
 * A gathered state of a project, the one a note's material was read from:
 * what becomes the starting point when the note is recorded (or when the
 * attempt rebases). For a plain directory it carries the encoded listing,
 * or null when the codec refused it.
 */
final class NoteBase
{
    public function __construct(
        public readonly string $kind,
        public readonly string $fingerprint,
        public readonly CarbonImmutable $at,
        public readonly ?string $headOid = null,
        public readonly ?string $branch = null,
        public readonly bool $detached = false,
        public readonly ?int $uncommittedCount = null,
        public readonly ?string $listing = null,
        public readonly int $listingCount = 0,
        public readonly bool $listingCapped = false,
    ) {
    }
}
