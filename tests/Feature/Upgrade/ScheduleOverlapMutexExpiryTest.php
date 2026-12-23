<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PortfolioScheduleEvents;
use Tests\TestCase;

/**
 * A scheduler process killed while one of the package's commands runs leaves
 * that command's overlap mutex in the cache. Each event sets its own expiry
 * (2 minutes), so the mutex of a dead run refuses the next run only until
 * that expiry passes, and the command then runs again; while the mutex is
 * held, the next run is refused, so a live run is never overlapped.
 *
 * Checked through the real Schedule events and the real mutex, as the
 * scheduler's own `schedule:run` consults them, on the two cache stores a
 * node keeps the scheduler's mutexes in: the database store (this suite's
 * default, its cache_locks table) and the file store.
 *
 * A run takes its mutex the way Event::run() does, through
 * shouldSkipDueToOverlapping(). A foreground event's run() then runs the
 * command and releases the mutex in finish(). A background event's run()
 * (the scan) starts `(command; artisan schedule:finish <mutex> $?) &` and
 * returns with the mutex still held; only that schedule:finish, run after
 * the command ends, releases it. A run killed before its release leaves the
 * mutex as it was taken. Neither command is started here (it would run in
 * another process against another application), so the release step of
 * each kind is called as the scheduler calls it.
 */
class ScheduleOverlapMutexExpiryTest extends TestCase
{
    use PortfolioScheduleEvents;

    /** The temporary directory the file store keeps its mutexes in, removed after the test. */
    private ?string $fileStorePath = null;

    protected function tearDown(): void
    {
        if ($this->fileStorePath !== null) {
            File::deleteDirectory($this->fileStorePath);
            $this->fileStorePath = null;
        }

        parent::tearDown();
    }

    #[Test]
    public function the_resolved_schedule_holds_exactly_the_three_package_events_in_order(): void
    {
        $this->assertSame(
            self::decidedEvents(),
            $this->resolvedPortfolioEvents(),
            'the package schedules scan, describe and pull every minute, each with its own 2-minute overlap mutex, the scan in the background',
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function eventsOnNodeStores(): array
    {
        $sets = [];
        foreach (['database', 'file'] as $store) {
            foreach (self::decidedEvents() as $entry) {
                $sets["{$entry['command']} on the {$store} store"] = [$store, $entry['command']];
            }
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('eventsOnNodeStores')]
    public function a_mutex_left_by_a_killed_run_refuses_the_next_run_until_its_expiry_and_then_lets_it_run(string $store, string $command): void
    {
        $decided = self::decidedEvent($command);
        $this->useCacheStore($store);
        $this->freezeSecond();

        $event = $this->resolvedEvent($decided);
        $seconds = $decided['expires_at'] * 60;

        $this->assertTrue($event->filtersPass($this->app), 'an idle command is due');

        // A run starts and is killed: its mutex is never released.
        $this->assertFalse($event->shouldSkipDueToOverlapping(), 'the run takes the mutex, as Event::run() takes it');
        $this->assertMutexHeld($store, $event, Carbon::now()->getTimestamp() + $seconds);

        $this->assertFalse($event->filtersPass($this->app), 'while the mutex is held the next run is refused: a live run is not overlapped');
        $this->assertTrue($event->shouldSkipDueToOverlapping(), 'and a run started anyway skips');

        $this->travel($seconds - 1)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'one second before the decided expiry the next run is still refused');

        $this->travel(2)->seconds();
        $this->assertTrue($event->filtersPass($this->app), 'one second after the decided expiry the dead run\'s mutex has lapsed and the command runs');

        $this->assertFalse($event->shouldSkipDueToOverlapping(), 'the next run takes the mutex');
        $this->assertFalse($event->filtersPass($this->app), 'and that live run is refused an overlap in turn');
    }

    #[Test]
    #[DataProvider('eventsOnNodeStores')]
    public function a_run_that_ends_releases_its_mutex_at_once(string $store, string $command): void
    {
        $decided = self::decidedEvent($command);
        $this->useCacheStore($store);
        $this->freezeSecond();

        $event = $this->resolvedEvent($decided);
        $this->assertSame($decided['run_in_background'], $event->runInBackground, 'fixture sanity: the event runs where it was decided to');

        $this->assertFalse($event->shouldSkipDueToOverlapping(), 'the run takes the mutex, as Event::run() takes it');
        $this->assertMutexHeld($store, $event, Carbon::now()->getTimestamp() + $decided['expires_at'] * 60);
        $this->assertFalse($event->filtersPass($this->app), 'fixture sanity: while it runs the next run is refused');

        if ($event->runInBackground) {
            // What the background command line runs once the command ends.
            $this->assertSame(0, Artisan::call('schedule:finish', ['id' => $event->mutexName(), 'code' => 0]));
        } else {
            // What Event::run() does once the foreground command returns.
            $event->finish($this->app, 0);
        }

        $this->assertTrue($event->filtersPass($this->app), 'the ended run released its mutex and the next run is due at once');
        if ($store === 'database') {
            $this->assertSame(0, DB::table('cache_locks')->count(), 'no lock row is left');
        } else {
            $this->assertNull(Cache::store()->getStore()->get(self::fileStoreLockKey(self::mutexKey($event))), 'no lock is left in the file store');
        }
    }

    /**
     * The mutex is held in the given store, under the store's own prefix and
     * the event's mutex name.
     */
    private function assertMutexHeld(string $store, Event $event, int $expiresAt): void
    {
        $key = self::mutexKey($event);

        if ($store === 'database') {
            $rows = DB::table('cache_locks')->get()->map(fn ($row) => [$row->key, (int) $row->expiration])->all();
            $this->assertSame([[$key, $expiresAt]], $rows, 'fixture sanity: the mutex is the one cache_locks row, under the store prefix and the mutex name, expiring after the decided minutes');
        } else {
            $owner = Cache::store()->getStore()->get(self::fileStoreLockKey($key));
            $this->assertIsString($owner, 'fixture sanity: the mutex is held in the file store under the mutex name');
            $this->assertNotSame('', $owner);
            $this->assertNotEmpty(File::allFiles($this->fileStorePath), 'fixture sanity: the file store wrote it into its own directory');
        }
    }

    /**
     * The key a file store keeps a lock of the given name under. Laravel 11's
     * FileStore::lock() keeps it under the name itself; Laravel 13's puts
     * "file-store-lock:" in front of the name. Any other framework line fails
     * here, so its naming is looked at before this check is trusted.
     */
    private static function fileStoreLockKey(string $name): string
    {
        return match ((int) explode('.', Application::VERSION)[0]) {
            11 => $name,
            13 => 'file-store-lock:'.$name,
        };
    }

    /**
     * Makes the given store the default one, as a node's CACHE_STORE does:
     * the scheduler's mutex reads the default store each time it is asked.
     * The database store uses the cache and cache_locks tables the suite
     * declares.
     */
    private function useCacheStore(string $store): void
    {
        if ($store === 'file') {
            $this->fileStorePath = storage_path('framework/cache/schedule-mutex-'.bin2hex(random_bytes(8)));
            File::ensureDirectoryExists($this->fileStorePath);
            config()->set('cache.stores.file', [
                'driver' => 'file',
                'path' => $this->fileStorePath,
                'lock_path' => $this->fileStorePath,
            ]);
        }

        Cache::forgetDriver($store);
        config()->set('cache.default', $store);

        $this->assertInstanceOf(
            $store === 'database' ? DatabaseStore::class : FileStore::class,
            Cache::store()->getStore(),
            "fixture sanity: the {$store} store is the default",
        );
        if ($store === 'database') {
            $this->assertSame(0, DB::table('cache_locks')->count(), 'fixture sanity: no lock is held yet');
        }
    }
}
