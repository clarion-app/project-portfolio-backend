<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * R17: the holder of a location is the claim with the higher epoch; equal
 * epochs resolve to the smaller node id in byte order. A claim never beats
 * itself, so a node's own row is never "beaten" by itself.
 *
 * `verdict()` (the only place a holder claim is compared with this node)
 * lands in a later task; this phase provides `beats()` only.
 */
final class Holding
{
    public static function beats(int $epochA, string $nodeA, int $epochB, string $nodeB): bool
    {
        if ($epochA !== $epochB) {
            return $epochA > $epochB;
        }

        return $nodeA < $nodeB;
    }
}
