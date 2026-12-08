<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Support\TextCut;

/**
 * R7: the top-level manifest. The one place a file is opened by a check.
 *
 * The five candidates are tried in priority order (composer.json,
 * package.json, pyproject.toml, Cargo.toml, go.mod). A candidate is read
 * only if the file list contains it, it is a regular file (not a link),
 * and it is at most `manifest_max_bytes`. A malformed or oversized
 * candidate is skipped (the next candidate is tried); a malformed file
 * never fails the check. Only string values are taken, cut with TextCut
 * (name 120, description 500). The hint is the manifest's language, or
 * for package.json TypeScript when a `tsconfig.json` is listed.
 */
final class Manifests
{
    /**
     * @param list<array{path: string, size: int, mtime: int}> $files
     * @return array{kind: string, name: ?string, description: ?string, hint: ?string}|null
     */
    public static function read(string $projectPath, array $files, int $maxBytes): ?array
    {
        $listed = [];
        foreach ($files as $file) {
            $listed[$file['path']] = true;
        }

        foreach ([
            ['composer.json', 'composer', 'PHP'],
            ['package.json', 'npm', null], // the hint needs the file list
            ['pyproject.toml', 'python', 'Python'],
            ['Cargo.toml', 'cargo', 'Rust'],
            ['go.mod', 'go', 'Go'],
        ] as [$file, $kind, $hint]) {
            if (!isset($listed[$file])) {
                continue;
            }

            $full = $projectPath.'/'.$file;
            $st = @lstat($full);
            if ($st === false || (($st['mode'] & 0170000) !== 0100000)) {
                continue; // a link: never read
            }
            if ($st['size'] > $maxBytes) {
                continue; // oversized: skipped, not an error
            }

            $content = @file_get_contents($full);
            if ($content === false) {
                continue;
            }

            [$name, $description, $malformed] = self::fields($file, $content);
            if ($malformed) {
                continue; // a malformed candidate is skipped; the next is tried
            }
            if ($hint === null) {
                $hint = isset($listed['tsconfig.json']) ? 'TypeScript' : 'JavaScript';
            }

            return [
                'kind'        => $kind,
                'name'        => TextCut::line($name, 120),
                'description' => TextCut::line($description, 500),
                'hint'        => $hint,
            ];
        }

        return null;
    }

    /**
     * The name and description of one manifest's content, and whether the
     * content is malformed for its kind (a malformed candidate is skipped,
     * the next in priority is tried). A valid manifest without a name or
     * description is not malformed.
     *
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    private static function fields(string $file, string $content): array
    {
        if ($file === 'composer.json' || $file === 'package.json') {
            try {
                $data = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return [null, null, true];
            }
            if (!is_array($data)) {
                return [null, null, true];
            }

            return [
                is_string($data['name'] ?? null) ? $data['name'] : null,
                is_string($data['description'] ?? null) ? $data['description'] : null,
                false,
            ];
        }

        if ($file === 'pyproject.toml') {
            return [
                self::tomlField($content, ['project', 'tool.poetry'], 'name'),
                self::tomlField($content, ['project', 'tool.poetry'], 'description'),
                false,
            ];
        }

        if ($file === 'Cargo.toml') {
            return [
                self::tomlField($content, ['package'], 'name'),
                self::tomlField($content, ['package'], 'description'),
                false,
            ];
        }

        // go.mod: `module <path>` (no description).
        if (preg_match('/^\s*module\s+(\S+)/m', $content, $m)) {
            return [$m[1], null, false];
        }

        return [null, null, false];
    }

    /**
     * A TOML line reader for `key = "string"` inside the named tables
     * (the manifests only ever need two string fields, and the line form
     * is the only form this reader accepts).
     */
    private static function tomlField(string $content, array $tables, string $key): ?string
    {
        $current = null;

        foreach (explode("\n", $content) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^\[([^\]]+)\]$/', $line, $m)) {
                $current = trim($m[1]);
                continue;
            }

            if ($current !== null && in_array($current, $tables, true)
                && preg_match('/^'.$key.'\s*=\s*"((?:[^"\\\\]|\\\\.)*)"\s*(?:#.*)?$/', $line, $m)) {
                return self::unescape($m[1]);
            }
        }

        return null;
    }

    /** Single-pass unescape of the TOML string escapes this reader admits. */
    private static function unescape(string $value): string
    {
        return (string) preg_replace_callback(
            '/\\\\(\\\\|"|n|t|r)/',
            static fn (array $m): string => match ($m[1]) {
                '\\'  => '\\',
                '"'   => '"',
                'n'   => "\n",
                't'   => "\t",
                'r'   => "\r",
                default => $m[0],
            },
            $value,
        );
    }
}
