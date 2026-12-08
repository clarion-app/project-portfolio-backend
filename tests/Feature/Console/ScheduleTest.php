<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Q-C4: the schedule registers one `project-portfolio:scan` event every
 * minute, `withoutOverlapping` with 2 minutes, `runInBackground`. The
 * registration is deferred (registered through `afterResolving`), so the
 * callback only runs once the scheduler is resolved: no query, nothing
 * queued at boot.
 */
class ScheduleTest extends TestCase
{
    public function test_the_schedule_registers_one_scan_event_every_minute_without_overlapping_in_background(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $events = $schedule->events();

        $scanEvents = array_values(array_filter($events, static function ($event) {
            return str_contains((string) $event->command, 'project-portfolio:scan');
        }));

        $this->assertCount(1, $scanEvents, 'one project-portfolio:scan event');
        $event = $scanEvents[0];

        $this->assertSame('* * * * *', $event->expression, 'every minute');
        $this->assertTrue($event->withoutOverlapping, 'withoutOverlapping');
        $this->assertSame(2, $event->expiresAt, 'withoutOverlapping(2)');
        $this->assertTrue($event->runInBackground, 'runInBackground');
    }
}
