<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

use Carbon\CarbonInterface;

/**
 * DM: activity is derived from last_change_at — active within 7 days,
 * quiet within 30 days, dormant beyond, and null before the first
 * successful check. The boundaries are inclusive: exactly 7 days is still
 * active, exactly 30 days is still quiet.
 */
final class ActivityState
{
    public static function of(?CarbonInterface $lastChange, CarbonInterface $now): ?string
    {
        if ($lastChange === null) {
            return null;
        }

        if ($lastChange->copy()->addDays(7)->greaterThanOrEqualTo($now)) {
            return 'active';
        }

        if ($lastChange->copy()->addDays(30)->greaterThanOrEqualTo($now)) {
            return 'quiet';
        }

        return 'dormant';
    }
}
