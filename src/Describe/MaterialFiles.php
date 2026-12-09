<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * The README and manifests of a project, picked from a file list that
 * `FileLister` produced (listed by git, not ignored, not matching a
 * secret pattern, a regular file and never a link) and read within their
 * bounds. The scan and the description material reader both use it, so
 * the fingerprint the scan stores is the fingerprint of what the reader
 * reads.
 *
 * - README: the first listed top-level file whose name, compared case
 *   insensitively, is one of README_NAMES, in that order of preference.
 * - Manifests: every listed top-level file among MANIFEST_NAMES, in that
 *   order, of at most `manifest_max_bytes`, whether or not it parses.
 *
 * Every file is `lstat`ed again just before it is opened and skipped
 * unless it is still a regular file, so a link or FIFO swapped in after
 * the listing is never followed or opened. Reads are bounded: the README
 * to its leading `readme_max_bytes`, a manifest to its bound (a manifest
 * that has grown past it is skipped). Never writes.
 */
final class MaterialFiles
{
    /** README names in order of preference, lower case. */
    public const README_NAMES = [
        'readme.md',
        'readme.markdown',
        'readme.rst',
        'readme.txt',
        'readme.adoc',
        'readme.org',
        'readme',
    ];

    /** The manifest names the scan recognises, in their fixed order. */
    public const MANIFEST_NAMES = [
        'composer.json',
        'package.json',
        'pyproject.toml',
        'Cargo.toml',
        'go.mod',
    ];

    private const READ_CHUNK = 8192;

    /**
     * The README and manifest names chosen from the listed files.
     *
     * @param list<array{path: string, size: int, mtime: int}> $files
     * @return array{readme: ?string, manifests: list<string>}
     */
    public static function select(array $files): array
    {
        $manifestMax = self::manifestMaxBytes();
        $topLevel = [];
        foreach ($files as $file) {
            if (!str_contains($file['path'], '/')) {
                $topLevel[] = $file;
            }
        }

        $readme = null;
        foreach (self::README_NAMES as $wanted) {
            foreach ($topLevel as $file) {
                if (strtolower($file['path']) === $wanted) {
                    $readme = $file['path'];
                    break 2;
                }
            }
        }

        $sizes = [];
        foreach ($topLevel as $file) {
            $sizes[$file['path']] = $file['size'];
        }
        $manifests = [];
        foreach (self::MANIFEST_NAMES as $name) {
            if (isset($sizes[$name]) && $sizes[$name] <= $manifestMax) {
                $manifests[] = $name;
            }
        }

        return ['readme' => $readme, 'manifests' => $manifests];
    }

    /**
     * Read the selected files' raw bytes (no cleaning). A file that is no
     * longer a regular file, cannot be opened, or (a manifest) has grown
     * past its bound is absent.
     *
     * @param array{readme: ?string, manifests: list<string>} $selection
     * @return array{readme: array{name: string, text: string}|null, manifests: list<array{name: string, text: string}>}
     */
    public static function read(string $path, array $selection): array
    {
        $readme = null;
        if ($selection['readme'] !== null) {
            $bytes = self::readBounded($path.'/'.$selection['readme'], self::readmeMaxBytes());
            if ($bytes !== null) {
                $readme = ['name' => $selection['readme'], 'text' => $bytes];
            }
        }

        $manifestMax = self::manifestMaxBytes();
        $manifests = [];
        foreach ($selection['manifests'] as $name) {
            // One byte past the bound tells a file that has grown since the
            // listing from one that is exactly at it.
            $bytes = self::readBounded($path.'/'.$name, $manifestMax + 1);
            if ($bytes !== null && strlen($bytes) <= $manifestMax) {
                $manifests[] = ['name' => $name, 'text' => $bytes];
            }
        }

        return ['readme' => $readme, 'manifests' => $manifests];
    }

    /**
     * The material fingerprint of a checked project's file list, or null
     * when the list is empty (nothing to describe).
     *
     * @param list<array{path: string, size: int, mtime: int}> $files
     */
    public static function fingerprint(string $path, array $files): ?string
    {
        if ($files === []) {
            return null;
        }

        $parts = self::read($path, self::select($files));

        return MaterialFingerprint::of($parts['readme'], $parts['manifests']);
    }

    /**
     * At most $max leading bytes of a regular file, or null. The file is
     * `lstat`ed right before it is opened, and the opened file must be the
     * one that was `lstat`ed.
     */
    private static function readBounded(string $file, int $max): ?string
    {
        $st = @lstat($file);
        if ($st === false || (($st['mode'] & 0170000) !== 0100000)) {
            return null; // a link, a FIFO, a device, a directory or gone
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $opened = @fstat($handle);
            if ($opened === false
                || $opened['ino'] !== $st['ino']
                || $opened['dev'] !== $st['dev']
                || (($opened['mode'] & 0170000) !== 0100000)
            ) {
                return null; // replaced between the lstat and the open
            }

            $bytes = '';
            while (strlen($bytes) < $max && !feof($handle)) {
                $chunk = fread($handle, min(self::READ_CHUNK, $max - strlen($bytes)));
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    break;
                }
                $bytes .= $chunk;
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    private static function readmeMaxBytes(): int
    {
        return max(0, (int) config('project-portfolio.readme_max_bytes', 65536));
    }

    private static function manifestMaxBytes(): int
    {
        return max(0, (int) config('project-portfolio.manifest_max_bytes', 262144));
    }
}
