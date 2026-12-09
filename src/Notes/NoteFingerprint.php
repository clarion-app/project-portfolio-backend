<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\ProjectPortfolio\Scan\Fingerprint;

/**
 * The note fingerprint: what a project looked like, for deciding whether
 * a change note is owed.
 *
 * Git: SHA-256 over NUL-joined fields: the domain tag, the head oid (empty
 * with no commits), the branch token (the branch, or NUL + `detached` when
 * detached), then each uncommitted entry's status and path, the entries
 * sorted by `status NUL path`. Sizes and mtimes are not part of it, so a
 * further edit to an already uncommitted file is not a change. The caller
 * leaves out secret-pattern names and cuts the branch first, the same way
 * on the scan side and the material side.
 *
 * Plain: exactly the scan's own plain fingerprint.
 */
final class NoteFingerprint
{
    public const GIT_TAG = 'project-portfolio/note/git/v1';

    /** @param list<array{status: string, path: string}> $entries */
    public static function git(?string $headOid, ?string $branch, bool $detached, array $entries): string
    {
        $lines = [];
        foreach ($entries as $entry) {
            $lines[] = $entry['status']."\0".$entry['path'];
        }
        sort($lines, SORT_STRING);

        $fields = [self::GIT_TAG, $headOid ?? '', $detached ? "\0detached" : ($branch ?? '')];
        foreach ($lines as $line) {
            $fields[] = $line;
        }

        return hash('sha256', implode("\0", $fields));
    }

    /** @param list<array{path: string, size: int, mtime: int}> $files */
    public static function plain(array $files): string
    {
        return Fingerprint::plain($files);
    }
}
