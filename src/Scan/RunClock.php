<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * R8: the run's clock. The sweep stops starting checks once the run's
 * elapsed time reaches `run_seconds`. The production binding is a
 * monotonic clock (`hrtime`); the tests bind a stepping clock. This
 * double replaces a clock, not the method under test.
 */
interface RunClock
{
    /** The run's elapsed seconds (monotonic). */
    public function elapsedSeconds(): float;
}
