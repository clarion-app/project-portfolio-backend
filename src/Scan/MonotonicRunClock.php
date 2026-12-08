<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * R8: the production `RunClock`. A monotonic clock (`hrtime`): one
 * instance per run, so `elapsedSeconds()` is the run's elapsed time since
 * the instance was created. The 45-second run budget is real time (a hung
 * call the operating system blocks is not interrupted — its claim lapses
 * after `claim_seconds`, research R8).
 */
final class MonotonicRunClock implements RunClock
{
    private float $startNs;

    public function __construct()
    {
        $this->startNs = hrtime(true);
    }

    public function elapsedSeconds(): float
    {
        return (hrtime(true) - $this->startNs) / 1_000_000_000;
    }
}
