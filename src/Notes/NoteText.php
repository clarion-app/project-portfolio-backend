<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\ProjectPortfolio\Describe\DescriptionText;

/**
 * A model's answer as a stored change note: the description's cleaning
 * rules (reasoning blocks removed, an unclosed one makes it unusable, one
 * line of plain text) with a 600-character limit. Null means unusable.
 */
final class NoteText
{
    /** The stored note's length limit, in characters. */
    public const MAX_CHARACTERS = 600;

    public static function clean(string $answer): ?string
    {
        return DescriptionText::clean($answer, self::MAX_CHARACTERS);
    }
}
