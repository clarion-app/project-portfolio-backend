<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\ProjectPortfolio\Settings\NodeSettings;

/**
 * The node's description limits in effect: requests per run and requests
 * per rolling 24 hours (saved on the Settings screen, else configuration),
 * read afresh on every call. 0 turns descriptions off.
 */
final class DescribeLimits
{
    public static function perRun(): int
    {
        return NodeSettings::current()->requestsPerRun;
    }

    public static function daily(): int
    {
        return NodeSettings::current()->requestsPerDay;
    }

    public static function anyZero(): bool
    {
        $settings = NodeSettings::current();

        return $settings->requestsPerRun === 0 || $settings->requestsPerDay === 0;
    }
}
