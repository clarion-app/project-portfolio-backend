<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * R5: the secret patterns, one table. Both the git pathspec exclusions
 * and the PHP post-filter are derived from it, so the two can never
 * diverge. The post-filter is defence in depth behind the pathspecs: it
 * runs over every listed path, case-insensitive for the basename rules
 * (mirroring the `icase` pathspecs).
 */
final class SecretPatterns
{
    /**
     * One row per pattern. `dir` marks a whole-directory rule (any path
     * component); `prefix` and `suffix` are basename rules.
     */
    private const PATTERNS = [
        ['dir', '.git'],
        ['dir', 'vendor'],
        ['dir', 'node_modules'],
        ['prefix', '.env'],
        ['prefix', 'id_'],
        ['prefix', 'credentials'],
        ['suffix', '.pem'],
        ['suffix', '.key'],
        ['suffix', '.pfx'],
    ];

    /** The git pathspec exclusions (one per pattern, same order). */
    public static function pathspecs(): array
    {
        return [
            ':(exclude,glob,icase)**/.git/**',
            ':(exclude,glob,icase)**/vendor/**',
            ':(exclude,glob,icase)**/node_modules/**',
            ':(exclude,glob,icase)**/.env*',
            ':(exclude,glob,icase)**/*.pem',
            ':(exclude,glob,icase)**/*.key',
            ':(exclude,glob,icase)**/*.pfx',
            ':(exclude,glob,icase)**/id_*',
            ':(exclude,glob,icase)**/credentials*',
        ];
    }

    /**
     * The PHP post-filter over a repository-relative path: true when the
     * path is under an excluded directory or its basename matches an
     * excluded prefix or suffix.
     */
    public static function matches(string $relativePath): bool
    {
        $parts = explode('/', str_replace('\\', '/', $relativePath));
        $base = strtolower(array_pop($parts));

        foreach (self::PATTERNS as [$kind, $needle]) {
            if ($kind === 'dir') {
                foreach ($parts as $part) {
                    if (strtolower($part) === $needle) {
                        return true;
                    }
                }
                continue;
            }
            if ($kind === 'prefix' && str_starts_with($base, $needle)) {
                return true;
            }
            if ($kind === 'suffix' && str_ends_with($base, $needle)) {
                return true;
            }
        }

        return false;
    }
}
