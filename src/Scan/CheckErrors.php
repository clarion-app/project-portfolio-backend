<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * R9: the check error codes and their fixed sentences. Every sentence is
 * at most 255 characters and names no path, user or node (the error is
 * stored per node and shown to the owner's users on every node).
 *
 * The six `git_*` codes come from the hardened git runner; the rest are
 * the check's own gates. A code without a sentence here is a bug:
 * `sentence()` falls back to a generic one so a column never holds an
 * empty message.
 */
final class CheckErrors
{
    private const SENTENCES = [
        'git_missing'       => 'The git program is not available on this node.',
        'git_timeout'       => 'A git command on this project took too long and was stopped.',
        'git_failed'        => 'Git could not read this repository.',
        'git_unsafe_config' => "This repository's git configuration is not safe to use.",
        'git_outside_allowed' => "This repository's data lies outside the allowed locations.",
        'git_unsafe_command'  => 'This git command is not allowed.',
        'outside_allowed'   => 'The project path lies outside the locations this node allows.',
        'relocated'         => 'The project directory was moved or replaced by a link.',
        'unreadable'        => "That directory cannot be read. The operating system account that runs Clarion's background work needs read access to it.",
        'check_timeout'     => 'Checking this project took too long and was stopped.',
    ];

    /** The fixed sentence for a code (255 characters or fewer). */
    public static function sentence(string $code): string
    {
        return self::SENTENCES[$code] ?? 'The check of this project failed.';
    }

    /** True when the code has a fixed sentence. */
    public static function known(string $code): bool
    {
        return isset(self::SENTENCES[$code]);
    }
}
