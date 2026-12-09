<?php

namespace ClarionApp\ProjectPortfolio\Notes;

/**
 * The stored form of a plain directory's listing:
 * base64(gzdeflate(the sorted `path NUL size NUL mtime LF` lines)).
 *
 * Paths are kept as the raw bytes listed (no JSON, which refuses invalid
 * UTF-8); base64 keeps the column text-safe. Above 8 MiB encoded,
 * encode() gives null and never throws, so a writer can store no listing
 * instead of failing its own transaction.
 */
final class NoteListingCodec
{
    /** The largest encoded listing stored, in bytes. */
    public const MAX_ENCODED_BYTES = 8 * 1024 * 1024;

    /** @param list<array{path: string, size: int, mtime: int}> $files */
    public static function encode(array $files): ?string
    {
        $lines = [];
        foreach ($files as $file) {
            $lines[] = $file['path']."\0".$file['size']."\0".$file['mtime']."\n";
        }
        sort($lines, SORT_STRING);

        $deflated = @gzdeflate(implode('', $lines));
        if (! is_string($deflated)) {
            return null;
        }

        // base64 is 4 bytes per 3: refuse before building a string that is too long.
        if (intdiv(strlen($deflated) + 2, 3) * 4 > self::MAX_ENCODED_BYTES) {
            return null;
        }

        return base64_encode($deflated);
    }

    /**
     * The listing, sorted by path bytes, sizes and mtimes as integers.
     * A value that is not a stored listing gives an empty list.
     *
     * @return list<array{path: string, size: int, mtime: int}>
     */
    public static function decode(string $encoded): array
    {
        $raw = base64_decode($encoded, true);
        if (! is_string($raw)) {
            return [];
        }
        $text = @gzinflate($raw);
        if (! is_string($text) || $text === '') {
            return [];
        }

        $files = [];
        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            $fields = explode("\0", $line);
            if (count($fields) !== 3) {
                continue;
            }
            $files[] = ['path' => $fields[0], 'size' => (int) $fields[1], 'mtime' => (int) $fields[2]];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }
}
