<?php

namespace Tests\Support;

use ClarionApp\ProjectPortfolio\Scan\RunClock;

/**
 * A `RunClock` that advances a fixed step on every `elapsedSeconds()`
 * call. The sweep checks the clock before starting each check, so the
 * step bounds how many checks one run starts: with a step of S and a
 * run budget of B, the run starts checks while N*S < B. This double
 * replaces a clock, not the method under test.
 */
final class StepRunClock implements RunClock
{
    private float $elapsed = 0.0;

    public function __construct(
        private readonly float $step,
    ) {
    }

    public function elapsedSeconds(): float
    {
        $this->elapsed += $this->step;

        return $this->elapsed;
    }

    /** The number of `elapsedSeconds()` calls so far. */
    public function calls(): int
    {
        return (int) ($this->elapsed / $this->step);
    }
}
