<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * The node's configured description limits: requests per run and requests
 * per rolling 24 hours. The provider's boot guard has already refused
 * anything that is not a whole number of at least 0; 0 turns descriptions
 * off.
 */
final class DescribeLimits
{
    public static function perRun(): int
    {
        return max(0, (int) config('project-portfolio.describe_per_run_limit', 20));
    }

    public static function daily(): int
    {
        return max(0, (int) config('project-portfolio.describe_daily_limit', 200));
    }

    public static function anyZero(): bool
    {
        return self::perRun() === 0 || self::daily() === 0;
    }
}
