<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\ProjectPortfolio\Describe\DescribeFailures;

/**
 * The package's own fixed failure sentences for a change-note attempt,
 * stored in the location's `note_reason`. Each is at most 255 characters
 * and contains nothing from a server or from the project. Material that
 * could not be read uses the check's own sentence (`CheckErrors`), and a
 * failed model request uses llm-client's.
 */
final class NoteFailures
{
    /** The answer left nothing after cleaning (shared with descriptions). */
    public const NO_USABLE_TEXT = DescribeFailures::NO_USABLE_TEXT;

    /** The note could not be saved (for example, its publish failed). */
    public const SAVE_FAILED = 'The change note could not be saved.';

    /** The project directory was gone when the job read the material (shared). */
    public const DIRECTORY_MISSING = DescribeFailures::DIRECTORY_MISSING;
}
