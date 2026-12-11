<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Scan\RunClock;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\SavesNodeSettings;
use Tests\Support\StepRunClock;
use Tests\TestCase;

/**
 * A saved scan interval takes effect by the next scan sweep. Shortened, a
 * location already scheduled further out is due once its last check is
 * at least the new interval ago, and the screen shows that earlier time.
 * Lengthened, it applies from each location's next check only. The order
 * the sweep takes due locations in (next check, then project id) and the
 * claim are unchanged.
 *
 * Driven through the real paths: projects added over HTTP, the first
 * check through the queue, `project-portfolio:scan` through Artisan, and
 * the times read back from the rows and over HTTP.
 */
class ScanIntervalSettingTest extends TestCase
{
    use ScanChecks;
    use SavesNodeSettings;

    private ProjectFixtures $fixtures;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->start = Carbon::parse('2026-12-10 09:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_location_scheduled_60_minutes_out_and_checked_31_minutes_ago_is_due_once_30_is_saved(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 60]);
        $id = $this->addAndCheck($this->fixtures->plainDir('project'));
        $this->assertSame($this->minute(60), $this->stored($id, 'next_check_at'), 'premise: scheduled an hour after its check');

        Carbon::setTestNow($this->start->copy()->addMinutes(31));
        $this->runScan();
        $this->assertSame($this->minute(0), $this->stored($id, 'last_checked_at'), 'premise: nothing saved, not due yet');

        $this->saveNodeSettings(['scan_interval_minutes' => 30]);
        $this->runScan();

        $this->assertSame($this->minute(31), $this->stored($id, 'last_checked_at'), 'the next sweep checks it');
        $this->assertSame($this->minute(61), $this->stored($id, 'next_check_at'), 'and schedules it 30 minutes on');
    }

    #[Test]
    public function a_lengthened_interval_applies_from_the_next_check_only(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 15]);
        $id = $this->addAndCheck($this->fixtures->plainDir('project'));
        $this->saveNodeSettings(['scan_interval_minutes' => 60]);

        Carbon::setTestNow($this->start->copy()->addMinutes(10));
        $this->runScan();
        $this->assertSame($this->minute(0), $this->stored($id, 'last_checked_at'), 'not due before its stored time');

        Carbon::setTestNow($this->start->copy()->addMinutes(16));
        $this->runScan();
        $this->assertSame($this->minute(16), $this->stored($id, 'last_checked_at'), 'still checked at the time stored under the shorter interval');
        $this->assertSame($this->minute(76), $this->stored($id, 'next_check_at'), 'the next check is 60 minutes on');

        Carbon::setTestNow($this->start->copy()->addMinutes(32));
        $this->runScan();
        $this->assertSame($this->minute(16), $this->stored($id, 'last_checked_at'), 'not checked again before the longer interval');
    }

    #[Test]
    public function the_shown_next_check_is_the_earlier_of_the_stored_time_and_the_last_check_plus_the_interval(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 60]);
        $id = $this->addAndCheck($this->fixtures->plainDir('project'));
        $this->assertSame($this->minute(60), $this->shownNextCheck($id), 'premise: nothing saved, the stored time');

        $this->saveNodeSettings(['scan_interval_minutes' => 30]);
        $this->assertSame($this->minute(30), $this->shownNextCheck($id), 'shortened: the last check plus 30 minutes');
        $this->assertSame($this->minute(30), $this->listedNextCheck($id), 'the list shows the same');

        $this->saveNodeSettings(['scan_interval_minutes' => 90]);
        $this->assertSame($this->minute(60), $this->shownNextCheck($id), 'lengthened: the stored time, until the next check');
        $this->assertSame($this->minute(60), $this->listedNextCheck($id));
    }

    #[Test]
    public function a_location_never_checked_shows_its_stored_next_check(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 60]);
        $id = $this->add($this->fixtures->plainDir('project'));
        $this->assertNull($this->locationRow($id)['last_checked_at'], 'premise: never checked');
        $stored = $this->stored($id, 'next_check_at');

        $this->saveNodeSettings(['scan_interval_minutes' => 30]);

        $this->assertSame($stored, $this->shownNextCheck($id), 'the stored time, as it is');
        $this->assertSame($stored, $this->listedNextCheck($id));
    }

    #[Test]
    public function the_sweep_takes_locations_due_by_the_saved_interval_in_order_and_leaves_a_claimed_one(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 60]);
        $a = $this->addAndCheck($this->fixtures->plainDir('a'));
        Carbon::setTestNow($this->start->copy()->addMinutes(2));
        $claimed = $this->addAndCheck($this->fixtures->plainDir('claimed'));
        Carbon::setTestNow($this->start->copy()->addMinutes(5));
        $b = $this->addAndCheck($this->fixtures->plainDir('b'));

        Carbon::setTestNow($this->start->copy()->addMinutes(40));
        $this->saveNodeSettings(['scan_interval_minutes' => 30]);
        $token = ScanClaims::claim(self::NODE_A, $claimed);
        $this->assertNotNull($token, 'premise: the location is claimed');
        $this->app->instance(RunClock::class, new StepRunClock(44)); // one check per run

        $this->runScan();
        $this->assertSame($this->minute(40), $this->stored($a, 'last_checked_at'), 'the earliest stored next check first');
        $this->assertSame($this->minute(5), $this->stored($b, 'last_checked_at'), 'one check per run');

        $this->app->instance(RunClock::class, new StepRunClock(44));
        $this->runScan();
        $this->assertSame($this->minute(40), $this->stored($b, 'last_checked_at'), 'then the next one');

        $this->app->instance(RunClock::class, new StepRunClock(44));
        $this->runScan();
        $this->assertSame($this->minute(2), $this->stored($claimed, 'last_checked_at'), 'a location claimed by another is left alone');
        $this->assertSame($token, $this->locationRow($claimed)['claim_token'], 'its claim is untouched');
    }

    // ------------------------------------------------------------------

    /** The time $minutes after the start, as stored (UTC, to the second). */
    private function minute(int $minutes): string
    {
        return $this->start->copy()->addMinutes($minutes)->toDateTimeString();
    }

    private function stored(string $id, string $column): string
    {
        $value = $this->locationRow($id)[$column];
        $this->assertNotNull($value, "{$column} is set");

        return Carbon::parse((string) $value, 'UTC')->toDateTimeString();
    }

    private function shownNextCheck(string $id): string
    {
        $this->lastProjectId = $id;

        return $this->utc($this->show()['location']['next_check_at']);
    }

    private function listedNextCheck(string $id): string
    {
        $user = \ClarionApp\Backend\Models\User::find($this->projectRow($id)['user_id']);
        $response = $this->actingAs($user)->getJson($this->api('/projects'));
        $response->assertStatus(200);
        foreach ($response->json('data') as $project) {
            if ($project['id'] === $id) {
                return $this->utc($project['location']['next_check_at']);
            }
        }
        $this->fail("{$id} is not listed");
    }

    private function utc(?string $iso): string
    {
        $this->assertNotNull($iso, 'a next check time is shown');

        return Carbon::parse($iso)->utc()->toDateTimeString();
    }
}
