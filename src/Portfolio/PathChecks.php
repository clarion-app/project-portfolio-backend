<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * The add path checks (contracts/api.md), run in API order after the
 * request-level `invalid` rule. Shared by the add and (later) the move.
 *
 * The order is exactly the API's: node id, allowed roots, containment
 * (before existence, S1), the resolved length (U4), existence, type,
 * readability. `already_added` is a database check and is decided by
 * ProjectAdder after these pass.
 *
 * Readability (S3) is advisory: `is_readable` and `opendir` judged under the
 * web server's account. A refusal never reveals what exists outside the
 * allowed roots.
 */
final class PathChecks
{
    /**
     * Run the path checks. Returns [refusal, realPath]: when a refusal is
     * returned, realPath is null; when all checks pass, realPath is the
     * resolved real path (a directory, readable, inside the roots).
     *
     * @return array{0: ?PathRefusal, 1: ?string}
     */
    public static function check(?string $nodeId, string $submitted): array
    {
        if ($nodeId === null) {
            return [PathRefusal::NodeNotConfigured, null];
        }

        $roots = AllowedRoots::resolved();

        if ($roots === []) {
            return [PathRefusal::NoAllowedLocations, null];
        }

        [$candidate, $fullyResolved] = self::candidate($submitted);

        // Containment is decided on the candidate before anything else about
        // the path (S1): a non-existent path, file, dangling link or
        // unreadable directory outside the roots all answer outside_allowed.
        if (! AllowedRoots::contains($candidate, $roots)) {
            return [PathRefusal::OutsideAllowed, null];
        }

        // A resolved real path longer than 4,096 bytes is invalid (U4).
        if (strlen($candidate) > 4096) {
            return [PathRefusal::Invalid, null];
        }

        if (! $fullyResolved) {
            return [PathRefusal::NotFound, null];
        }

        if (! is_dir($candidate)) {
            return [PathRefusal::NotDirectory, null];
        }

        if (! self::readable($candidate)) {
            return [PathRefusal::Unreadable, null];
        }

        return [null, $candidate];
    }

    /**
     * The candidate real location (S1). When the whole submitted path
     * resolves, the candidate is its real path (FR-003) and it is fully
     * resolved. Otherwise the candidate is the nearest resolvable ancestor's
     * real path joined with the remaining components, lexically normalised;
     * the remaining components do not exist, so none of them can be a link.
     *
     * @return array{0: string, 1: bool} [candidate, fullyResolved]
     */
    private static function candidate(string $submitted): array
    {
        $real = @realpath($submitted);
        if ($real !== false) {
            return [$real, true];
        }

        $components = array_values(array_filter(
            explode('/', $submitted),
            static fn (string $c): bool => $c !== ''
        ));

        // Walk up (component by component, as typed) to the nearest ancestor
        // that realpath resolves. An ancestor that cannot be traversed
        // resolves no further, so the walk stops at the last one that does.
        $ancestorReal = false;
        $ancestorCount = 0;
        for ($i = count($components); $i >= 0; $i--) {
            $prefix = '/'.implode('/', array_slice($components, 0, $i));
            $ancestorReal = @realpath($prefix);
            if ($ancestorReal !== false) {
                $ancestorCount = $i;

                break;
            }
        }

        if ($ancestorReal === false) {
            // The root always resolves; this is only reached if it did not.
            $ancestorReal = '/';
            $ancestorCount = 0;
        }

        $stack = [];
        foreach (array_slice($components, $ancestorCount) as $c) {
            if ($c === '.') {
                continue;
            }
            if ($c === '..') {
                array_pop($stack);
                continue;
            }
            $stack[] = $c;
        }

        $candidate = $stack === []
            ? $ancestorReal
            : $ancestorReal.'/'.implode('/', $stack);

        return [$candidate, false];
    }

    /**
     * Advisory readability (S3): the directory must be readable and openable
     * under the web server's account.
     */
    private static function readable(string $path): bool
    {
        if (! is_readable($path)) {
            return false;
        }

        $handle = @opendir($path);
        if ($handle === false) {
            return false;
        }
        closedir($handle);

        return true;
    }
}
