<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Git\RemoteAddress;
use ClarionApp\ProjectPortfolio\Support\TextCut;

/**
 * The one line of git's own text a `fetch_failed` or `update_failed`
 * sentence may carry:
 * - every line naming key material or a token is dropped first;
 * - of the rest, the first `fatal:` or `error:` line, else the last
 *   non-empty line;
 * - URL userinfo, the scp user and URL query strings removed;
 * - one line of at most 200 characters, control characters removed,
 *   never splitting a character.
 */
final class GitText
{
    public const MAX_CHARACTERS = 200;

    /** A line containing any of these (case-insensitive) is never kept. */
    private const SECRET_MARKERS = ['PRIVATE KEY', 'ghp_', 'github_pat_', 'glpat-', 'Bearer ', 'token='];

    public static function sanitise(string $text): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            if (trim($line) === '' || self::namesASecret($line)) {
                continue;
            }
            $lines[] = $line;
        }

        if ($lines === []) {
            return '';
        }

        $chosen = $lines[count($lines) - 1];
        foreach ($lines as $line) {
            $start = ltrim($line);
            if (str_starts_with($start, 'fatal:') || str_starts_with($start, 'error:')) {
                $chosen = $line;
                break;
            }
        }

        return (string) TextCut::line(RemoteAddress::redactText($chosen), self::MAX_CHARACTERS);
    }

    private static function namesASecret(string $line): bool
    {
        foreach (self::SECRET_MARKERS as $marker) {
            if (stripos($line, $marker) !== false) {
                return true;
            }
        }

        return false;
    }
}
