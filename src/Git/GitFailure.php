<?php

namespace ClarionApp\ProjectPortfolio\Git;

use RuntimeException;

/**
 * A git failure: a fixed code and a fixed sentence (R9). The sentence never
 * carries git's own output text, a path, a user id or a node id — so nothing
 * from disk can leak and the length is known (≤ 255).
 */
final class GitFailure extends RuntimeException
{
    private function __construct(
        private string $failureCode,
        string $sentence,
    ) {
        parent::__construct($sentence);
    }

    /** `git_binary` set to a path that does not exist. */
    public static function missing(): self
    {
        return new self('git_missing', 'The git program is not available on this node.');
    }

    /** A git command slept past `git_timeout_seconds`. */
    public static function timeout(): self
    {
        return new self('git_timeout', 'A git command on this project took too long and was stopped.');
    }

    /** A corrupt repository (git itself could not read it). */
    public static function failed(): self
    {
        return new self('git_failed', 'Git could not read this repository.');
    }

    /** A filter driver name with characters outside the allowed set. */
    public static function unsafeConfig(): self
    {
        return new self('git_unsafe_config', "This repository's git configuration is not safe to use.");
    }

    /** The git directory, common directory or object alternates lie outside the allowed roots. */
    public static function outsideAllowed(): self
    {
        return new self('git_outside_allowed', "This repository's data lies outside the allowed locations.");
    }

    /** A command outside the allowlist (a defence-in-depth refusal; it never reaches a check). */
    public static function unsafeCommand(): self
    {
        return new self('git_unsafe_command', 'This git command is not allowed.');
    }

    public function code(): string
    {
        return $this->failureCode;
    }
}
