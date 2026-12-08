<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * R5/R6: the two fingerprints.
 *
 * - The plain directory's: SHA-256 over the sorted `path NUL size NUL
 *   mtime` lines of the listed regular files.
 * - The git repository's: SHA-256 of the HEAD oid, the branch name and
 *   the uncommitted part. The uncommitted part is the sorted status
 *   entries, each with the entry's lstat size and mtime when the entry
 *   is a regular file (the empty string when the work tree is clean).
 *
 * The fingerprints use the raw mtimes (no capping): a change must be
 * detected exactly. Capping at now applies to the derived times only.
 */
final class Fingerprint
{
    /** @param list<array{path: string, size: int, mtime: int}> $files */
    public static function plain(array $files): string
    {
        $lines = [];
        foreach ($files as $file) {
            $lines[] = $file['path']."\0".$file['size']."\0".$file['mtime']."\n";
        }
        sort($lines);

        return hash('sha256', implode('', $lines));
    }

    /**
     * The uncommitted part: one sorted line per status entry, with the
     * entry's lstat size and mtime when the entry is a regular file.
     *
     * @param list<array{type: string, path: string}> $entries
     */
    public static function uncommittedPart(string $projectPath, array $entries): string
    {
        $lines = [];
        foreach ($entries as $entry) {
            $line = $entry['type'].' '.$entry['path'];

            $st = @lstat($projectPath.'/'.$entry['path']);
            if ($st !== false && (($st['mode'] & 0170000) === 0100000)) {
                $line .= ' '.$st['size'].' '.$st['mtime'];
            }

            $lines[] = $line;
        }
        sort($lines);

        return implode("\n", $lines);
    }

    /** The uncommitted fingerprint (the hash of the part; the hash of the empty string when clean). */
    public static function uncommitted(string $part): string
    {
        return hash('sha256', $part);
    }

    /** The git fingerprint: SHA-256 of the HEAD oid, the branch and the uncommitted part. */
    public static function git(?string $headOid, ?string $branch, string $uncommittedPart): string
    {
        return hash('sha256', ($headOid ?? '')."\n".($branch ?? '')."\n".$uncommittedPart);
    }
}
