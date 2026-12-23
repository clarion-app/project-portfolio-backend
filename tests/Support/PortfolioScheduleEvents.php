<?php

namespace Tests\Support;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

/**
 * The package's three scheduled events as decided (command, every minute,
 * withoutOverlapping with its own 2-minute mutex, the scan in the
 * background), and the same events as the resolved Schedule holds them now,
 * so an event that is missing, added, reordered or registered differently
 * shows up as a difference.
 *
 * Mutexes are looked up under the default cache store's own prefix, never a
 * prefix written here: the harness's default prefix differs between
 * framework lines.
 */
trait PortfolioScheduleEvents
{
    /**
     * The decided events, in registration order.
     *
     * @return list<array{command: string, command_line: string, expression: string, expires_at: int, run_in_background: bool, without_overlapping: bool, on_one_server: bool}>
     */
    private static function decidedEvents(): array
    {
        $events = [];
        foreach (['project-portfolio:scan' => true, 'project-portfolio:describe' => false, 'project-portfolio:pull' => false] as $command => $background) {
            $events[] = [
                'command' => $command,
                'command_line' => "php artisan {$command}",
                'expression' => '* * * * *',
                'expires_at' => 2,
                'run_in_background' => $background,
                'without_overlapping' => true,
                'on_one_server' => false,
            ];
        }

        return $events;
    }

    /** @return array{command: string, command_line: string, expression: string, expires_at: int, run_in_background: bool, without_overlapping: bool, on_one_server: bool} */
    private static function decidedEvent(string $command): array
    {
        foreach (self::decidedEvents() as $entry) {
            if ($entry['command'] === $command) {
                return $entry;
            }
        }

        throw new \RuntimeException("{$command} is not a decided event");
    }

    /**
     * The package's events on the resolved Schedule, in registration order,
     * described with the fields decidedEvents() lists.
     *
     * @return list<array<string, mixed>>
     */
    private function resolvedPortfolioEvents(): array
    {
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $line = Event::normalizeCommand((string) $event->command);
            if (!str_starts_with($line, 'php artisan project-portfolio:')) {
                continue;
            }
            $events[] = [
                'command' => substr($line, strlen('php artisan ')),
                'command_line' => $line,
                'expression' => $event->expression,
                'expires_at' => $event->expiresAt,
                'run_in_background' => $event->runInBackground,
                'without_overlapping' => $event->withoutOverlapping,
                'on_one_server' => $event->onOneServer,
            ];
        }

        return $events;
    }

    /** The resolved Schedule's event running the given command line. */
    private function resolvedEvent(array $decided): Event
    {
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (Event::normalizeCommand((string) $event->command) === $decided['command_line']) {
                return $event;
            }
        }

        $this->fail("{$decided['command']} is not on the schedule");
    }

    /** The key the default store keeps the event's mutex under. */
    private static function mutexKey(Event $event): string
    {
        return Cache::store()->getPrefix().$event->mutexName();
    }
}
