<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * R17: the three ways this node's location row relates to the record's
 * holder claim.
 *
 * - Holds: this node holds the claim (its row's epoch/node beat the
 *   record's, or the record names this node).
 * - HoldsStale: this node holds the claim but the record's epoch is
 *   higher (the record moved on); the holder reasserts from its row.
 * - Superseded: another node holds a stronger claim; this node's row is
 *   dropped by the clean-up.
 */
enum HoldingVerdict
{
    case Holds;
    case HoldsStale;
    case Superseded;
}
