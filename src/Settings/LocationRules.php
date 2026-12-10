<?php

namespace ClarionApp\ProjectPortfolio\Settings;

/**
 * The rules for allowed location entries. Pure, apart from status() and
 * wholeDisk(), which look at the file system.
 *
 * - normalise(): screen input only. Trims surrounding U+0020 spaces
 *   (nothing else), collapses runs of "/", drops a trailing "/" (keeping
 *   "/" itself), then refuses (null) a result that is empty, relative,
 *   not valid UTF-8, holds a C0, DEL or C1 character, has a "." or ".."
 *   segment, or is longer than 4,096 bytes. "." and ".." are refused
 *   rather than resolved, because resolving them lexically can disagree
 *   with realpath through a symlink.
 * - storedFormValid(): the looser read rule for a saved entry (absolute,
 *   at most 4,096 bytes, valid UTF-8, no control character; dot segments
 *   accepted, as a list copied from the configuration may hold them).
 * - fromConfiguration(): the only producer of the configuration-sourced
 *   list. Entries are split on ":" and PHP trim()med exactly as the
 *   allowed roots have always been read; empty and relative entries are
 *   dropped; slashes are collapsed; duplicates are dropped keeping the
 *   first. Every remaining entry stays in effect; the flag says whether
 *   the whole list could be saved.
 * - key(): the lowercase hex sha256 of an entry, so no path travels in a
 *   URL.
 */
final class LocationRules
{
    public const MAX_BYTES = 4096;

    public const MAX_ENTRIES = 100;

    public static function normalise(mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }

        $path = self::collapse(trim($input, ' '));

        if ($path === '' || $path[0] !== '/') {
            return null;
        }

        if (! self::cleanText($path) || strlen($path) > self::MAX_BYTES) {
            return null;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $path;
    }

    public static function storedFormValid(string $entry): bool
    {
        return $entry !== ''
            && $entry[0] === '/'
            && strlen($entry) <= self::MAX_BYTES
            && self::cleanText($entry);
    }

    /** @return array{0: list<string>, 1: bool} the entries and whether all can be saved */
    public static function fromConfiguration(string $raw): array
    {
        $entries = [];
        $seen = [];

        foreach (explode(':', $raw) as $entry) {
            $entry = trim($entry);

            if ($entry === '' || $entry[0] !== '/') {
                continue; // empty or relative: allows nothing
            }

            $entry = self::collapse($entry);

            if (isset($seen[$entry])) {
                continue;
            }

            $seen[$entry] = true;
            $entries[] = $entry;
        }

        $savable = count($entries) <= self::MAX_ENTRIES;
        foreach ($entries as $entry) {
            if (! self::storedFormValid($entry)) {
                $savable = false;
                break;
            }
        }

        return [$entries, $savable];
    }

    public static function key(string $entry): string
    {
        return hash('sha256', $entry);
    }

    /** @return 'directory'|'not_found'|'not_directory' */
    public static function status(string $entry): string
    {
        $real = self::real($entry);

        if ($real === false) {
            return 'not_found';
        }

        return is_dir($real) ? 'directory' : 'not_directory';
    }

    public static function wholeDisk(string $entry): bool
    {
        return $entry === '/' || self::real($entry) === '/';
    }

    /** realpath(), false for a path holding NUL (which realpath() would throw on). */
    private static function real(string $entry): string|false
    {
        if (str_contains($entry, "\0")) {
            return false;
        }

        return @realpath($entry);
    }

    /** Runs of "/" become one; a trailing "/" is dropped unless the path is "/". Byte-wise, so invalid UTF-8 is kept as is. */
    private static function collapse(string $path): string
    {
        $path = (string) preg_replace('#/{2,}#', '/', $path);

        if (strlen($path) > 1 && str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }

        return $path;
    }

    /** Valid UTF-8 with no C0, DEL or C1 character. */
    private static function cleanText(string $text): bool
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return false;
        }

        return preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $text) === 0;
    }
}
