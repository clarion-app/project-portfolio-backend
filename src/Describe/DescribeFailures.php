<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * The package's own fixed failure sentences for a description attempt,
 * stored in the location's `describe_reason`. Each is at most 255
 * characters and contains nothing from a server or from the project.
 * Material that could not be read uses the check's own sentence
 * (`CheckErrors`), and a failed model request uses llm-client's.
 */
final class DescribeFailures
{
    /** The answer left nothing after cleaning. */
    public const NO_USABLE_TEXT = DescriptionText::NO_USABLE_TEXT;

    /** The project record could not be saved (for example, its publish failed). */
    public const SAVE_FAILED = 'The description could not be saved.';

    /** The project directory was gone when the job read the material. */
    public const DIRECTORY_MISSING = MaterialOutcome::DIRECTORY_MISSING_SENTENCE;
}
