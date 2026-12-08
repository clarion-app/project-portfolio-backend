<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * R17: a new holding takes max(previous + 1, now in ms) — an epoch never
 * goes backwards, and a future previous (a replayed claim or a skewed
 * clock) still advances by one. Values are 64-bit. The clock is Laravel's
 * now(), so tests can freeze it with Carbon::setTestNow().
 */
final class HolderEpoch
{
    public static function next(?int $previous): int
    {
        $now = now()->getTimestampMs();

        if ($previous === null) {
            return $now;
        }

        return max($previous + 1, $now);
    }
}
