<?php

namespace Tests\Feature\Settings;

use Carbon\Carbon;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * A long-running queue worker sees a saved setting at its next job, with
 * no restart: one worker loop takes two queued checks, the scan interval
 * is saved between them, and the second check schedules its next check
 * with the saved interval while the first kept the configured one.
 */
class WorkerFreshnessTest extends TestCase
{
    use ScanChecks;
    use SavesNodeSettings;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        config(['project-portfolio.scan_interval_minutes' => 15]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function one_worker_loop_uses_a_scan_interval_saved_between_two_checks(): void
    {
        $first = $this->add($this->fixtures->plainDir('first'));
        $second = $this->add($this->fixtures->plainDir('second'));
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: two checks are queued');

        $processed = [];
        Event::listen(JobProcessed::class, function (JobProcessed $event) use (&$processed): void {
            $processed[] = $event->job->resolveName();
            if (count($processed) === 1) {
                $this->saveNodeSettings(['scan_interval_minutes' => 40]);
            }
        });

        // One worker loop (not one process per job): it stops once both
        // jobs are done.
        Artisan::call('queue:work', [
            'connection'        => 'database',
            '--queue'           => (string) config('project-portfolio.queue', 'default'),
            '--max-jobs'        => 2,
            '--stop-when-empty' => true,
            '--sleep'           => 0,
            '--timeout'         => 0,
            '--memory'          => 4096,
        ]);

        $this->assertCount(2, $processed, 'the worker took both checks');
        $this->assertNoFailedJobs();
        $now = Carbon::now('UTC');
        $this->assertSame($now->copy()->addMinutes(15)->toDateTimeString(), $this->nextCheck($first), 'the first check used the configured interval');
        $this->assertSame($now->copy()->addMinutes(40)->toDateTimeString(), $this->nextCheck($second), 'the second check used the interval saved meanwhile');
    }

    private function nextCheck(string $id): string
    {
        $row = $this->locationRow($id);
        $this->assertNotNull($row['last_checked_at'], 'premise: checked');

        return Carbon::parse((string) $row['next_check_at'], 'UTC')->toDateTimeString();
    }
}
