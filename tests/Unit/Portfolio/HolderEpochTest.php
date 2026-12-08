<?php

namespace Tests\Unit\Portfolio;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Portfolio\HolderEpoch;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R17: a new holding takes max(previous + 1, now in ms) — an epoch never
 * goes backwards, a future previous (a replayed claim or a skewed clock)
 * still advances by one, and values are 64-bit, well beyond 2^32.
 */
class HolderEpochTest extends TestCase
{
    #[After]
    protected function clearTestNow(): void
    {
        Carbon::setTestNow();
    }

    #[Test]
    public function next_of_null_is_now_in_milliseconds(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00.000');
        Carbon::setTestNow($now);

        $this->assertSame($now->getTimestampMs(), HolderEpoch::next(null));
    }

    #[Test]
    public function next_of_a_future_previous_advances_by_one(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00.000');
        Carbon::setTestNow($now);

        $previous = $now->getTimestampMs() + 1000;

        $this->assertSame($previous + 1, HolderEpoch::next($previous));
    }

    #[Test]
    public function next_of_a_past_previous_is_now(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00.000');
        Carbon::setTestNow($now);

        $this->assertSame($now->getTimestampMs(), HolderEpoch::next($now->getTimestampMs() - 1000));
    }

    #[Test]
    public function values_beyond_2_to_the_32_are_kept(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00.000');
        Carbon::setTestNow($now);

        // A future timestamp well beyond 2^32 ms (2^32 ms is a 1970
        // timestamp, so a value merely above it would be in the past and
        // max() would return now instead).
        $previous = $now->getTimestampMs() + 1000;
        $this->assertTrue($previous > 2 ** 32, 'premise: the previous is beyond 2^32');

        $this->assertSame($previous + 1, HolderEpoch::next($previous));
    }
}
