<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Support\LocationKey;

/**
 * R17: the holder of a location is the claim with the higher epoch; equal
 * epochs resolve to the smaller node id in byte order. A claim never beats
 * itself, so a node's own row is never "beaten" by itself.
 *
 * `verdict()` is the single place a holder claim is compared with this node.
 * It is pure: it never writes. The row's epoch is raised only by the sweep's
 * HolderReconciler (U9), so a GET never writes.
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

    /**
     * R17, the three ways this node's location row relates to the record's
     * holder claim, with k = LocationKey::for($me, $row->path):
     *
     * 1. The record names $me and its location_key is k → Holds (also when
     *    the record's epoch is higher than the row's — the sweep raises the
     *    row's epoch, no publish). If the record's epoch is lower (an older
     *    item of this node's own applied late) → HoldsStale.
     * 2. Otherwise, the record's claim beats this node's (the row's) claim →
     *    Superseded.
     * 3. Otherwise → HoldsStale: the record shows an older claim than the one
     *    this node holds (a stale publish).
     */
    public static function verdict(Project $record, ProjectLocation $row, string $me): HoldingVerdict
    {
        $k = LocationKey::for($me, $row->path);

        if ($record->node_id === $me && $record->location_key === $k) {
            return ((int) $record->holder_epoch) >= ((int) $row->holder_epoch)
                ? HoldingVerdict::Holds
                : HoldingVerdict::HoldsStale;
        }

        if (self::beats(
            (int) $record->holder_epoch,
            (string) $record->node_id,
            (int) $row->holder_epoch,
            $me,
        )) {
            return HoldingVerdict::Superseded;
        }

        return HoldingVerdict::HoldsStale;
    }
}
