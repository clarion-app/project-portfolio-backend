<?php

namespace ClarionApp\ProjectPortfolio\Notes;

/**
 * What an uncommitted status entry (porcelain v2 type and XY letters) is,
 * decided in one fixed order. The work tree column (Y) comes first,
 * because it says what is on disk now:
 *
 * `?` new; Y = D deleted; Y = A (intent to add) new; X = A new; X = D
 * deleted; anything else (types 1, 2, u) modified.
 */
final class UncommittedStatus
{
    public const NEW = 'new';
    public const MODIFIED = 'modified';
    public const DELETED = 'deleted';

    /** @param array{type: string, staged: string, worktree: string} $entry */
    public static function of(array $entry): string
    {
        $x = $entry['staged'] ?? '';
        $y = $entry['worktree'] ?? '';

        return match (true) {
            ($entry['type'] ?? '') === '?' => self::NEW,
            $y === 'D' => self::DELETED,
            $y === 'A' => self::NEW,
            $x === 'A' => self::NEW,
            $x === 'D' => self::DELETED,
            default => self::MODIFIED,
        };
    }
}
