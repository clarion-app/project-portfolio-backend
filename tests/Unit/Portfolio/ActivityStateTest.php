<?php

namespace Tests\Unit\Portfolio;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Portfolio\ActivityState;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DM: activity is derived from last_change_at — active within 7 days,
 * quiet within 30 days, dormant beyond, and null before the first
 * successful check. The boundaries are inclusive: exactly 7 days is still
 * active, exactly 30 days is still quiet.
 */
class ActivityStateTest extends TestCase
{
    #[After]
    protected function clearTestNow(): void
    {
        Carbon::setTestNow();
    }

    #[DataProvider('states')]
    #[Test]
    public function the_state_is_derived_from_last_change_at(?int $days, ?int $seconds, ?string $expected): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        $lastChange = $days !== null
            ? $now->clone()->subDays($days)->subSeconds((int) $seconds)
            : null;

        $this->assertSame($expected, ActivityState::of($lastChange, $now));
    }

    /** @return array<string, array{0: ?int, 1: ?int, 2: ?string}> */
    public static function states(): array
    {
        return [
            'a change six days ago is active'        => [6, 0, 'active'],
            'exactly seven days is still active'    => [7, 0, 'active'],
            'seven days plus a second is quiet'     => [7, 1, 'quiet'],
            'twenty-nine days is quiet'            => [29, 0, 'quiet'],
            'exactly thirty days is still quiet'   => [30, 0, 'quiet'],
            'thirty days plus a second is dormant' => [30, 1, 'dormant'],
            'no change yet is null'                => [null, null, null],
        ];
    }
}
