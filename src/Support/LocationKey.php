<?php

namespace ClarionApp\ProjectPortfolio\Support;

use Ramsey\Uuid\Uuid;

/**
 * R2: a location key is the uuid5 of (node id NUL real path) under the
 * fixed namespace. The user id is not an input, so a key is stable across
 * users and never depends on one. The NUL separator keeps adjacent
 * segments from colliding.
 */
final class LocationKey
{
    /** The fixed namespace (never change). */
    private const NAMESPACE = '3c6e0b8a-1480-4f1e-9d2a-148000000001';

    public static function for(string $nodeId, string $realPath): string
    {
        return (string) Uuid::uuid5(self::NAMESPACE, $nodeId . "\0" . $realPath);
    }
}
