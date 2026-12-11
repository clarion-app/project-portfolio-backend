<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * When a project is next due for a scheduled pull, under the pull interval
 * in effect now.
 *
 * Each attempt stamps `pull_next_at` with the interval (or, after
 * failures, the back-off) in effect when it ran. The project is due at
 * that stamp, or earlier when the start of its last attempt plus the wait
 * under the interval in effect now has come: so a shortened interval, or
 * a reset after a long saved one, never waits out a longer schedule
 * stamped earlier. A lengthened interval applies from the next attempt,
 * whose stamp uses it. With an unchanged interval the two are the same
 * time. A project never attempted keeps its stored first pull time.
 */
final class PullDue
{
    /**
     * The minutes after an attempt's start that the next attempt waits
     * with $failures consecutive failures recorded: the interval, doubled
     * for each failure after the first, capped at the larger of the
     * interval and the back-off cap.
     */
    public static function waitMinutes(int $failures, int $interval): int
    {
        $cap = max($interval, PullSettings::backoffCapMinutes());
        $minutes = $interval;
        for ($i = 1; $i < $failures && $minutes < $cap; $i++) {
            $minutes *= 2;
        }

        return min($minutes, $cap);
    }

    /**
     * The due time: the stamp, or the last start plus the wait under
     * $interval when that is earlier. Null when nothing is stamped yet.
     */
    public static function at(mixed $next, mixed $started, int $failures, int $interval): ?CarbonInterface
    {
        if ($next === null) {
            return null;
        }

        $next = self::time($next);
        if ($started === null) {
            return $next;
        }

        $byInterval = self::time($started)->copy()->addMinutes(self::waitMinutes(max(0, $failures), $interval));

        return $byInterval->lessThan($next) ? $byInterval : $next;
    }

    private static function time(mixed $value): CarbonInterface
    {
        return $value instanceof CarbonInterface ? $value : Carbon::parse((string) $value);
    }
}
