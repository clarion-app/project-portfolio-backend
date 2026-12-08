<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\ActionRefusals;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\DirectorySnapshot;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q (T078, US4): the project actions. Check now checks ahead of schedule;
 * Pause stops the scheduled checks (sweep and job) and is idempotent;
 * Resume checks straight away and is idempotent; Remove deletes this node's
 * location, soft-deletes the record (the soft delete is published) and
 * touches nothing on disk. A check now on a paused project is refused 409
 * `paused` with the fixed sentence.
 */
class ProjectActionsTest extends TestCase
{
    use ScanChecks;
    use ActionRefusals;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function check_now_checks_ahead_of_schedule(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00', 'UTC');
        Carbon::setTestNow($now);

        $dir = $this->fixtures->plainDir('code');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check (the queue is now empty)

        $response = $this->actingAs($user)->post($this->api('/projects/'.$id.'/check'), []);
        $response->assertStatus(202, $response->getContent());

        $row = $this->locationRow($id);
        $this->assertNotNull($row['check_requested_at'], 'check now sets check_requested_at');
        $this->assertLessThanOrEqual(
            $now->copy()->addSeconds(5)->toDateTimeString(),
            $row['next_check_at'],
            'check now makes the project due now'
        );
        $this->assertSame(1, DB::table('jobs')->count(), 'check now queues a job');

        $this->workQueueOnce(); // runs the check
        $this->assertNotNull(
            $this->locationRow($id)['last_checked_at'],
            'the queued check updates last_checked_at'
        );
    }

    #[Test]
    public function check_now_is_refused_when_paused(): void
    {
        $dir = $this->fixtures->plainDir('code');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce();
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);

        $response = $this->actingAs($user)->post($this->api('/projects/'.$id.'/check'), []);
        $this->assertConflict($response, 'paused', null, $user->id, self::NODE_A);
    }

    #[Test]
    public function pause_stops_the_scheduled_checks_and_is_idempotent(): void
    {
        $dir = $this->fixtures->plainDir('code');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it
        $checkedAt = $this->locationRow($id)['last_checked_at'];
        $this->assertNotNull($checkedAt, 'the add check completed');

        $response = $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'), []);
        $response->assertStatus(200, $response->getContent());
        $this->assertTrue((bool) $this->projectRow($id)['paused'], 'pause sets paused');

        // Idempotent.
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);
        $this->assertTrue((bool) $this->projectRow($id)['paused'], 'pause is idempotent (still paused)');

        // Excluded from the sweep.
        $this->makeDue($id);
        $this->runScan();
        $this->assertSame($checkedAt, $this->locationRow($id)['last_checked_at'], 'a paused project is not checked by the sweep');

        // Excluded from the job.
        CheckProjectJob::dispatch($id);
        $this->workQueueOnce();
        $this->assertSame($checkedAt, $this->locationRow($id)['last_checked_at'], 'a paused project is not checked by the job');
    }

    #[Test]
    public function resume_checks_straight_away_and_is_idempotent(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00', 'UTC');
        Carbon::setTestNow($now);

        $dir = $this->fixtures->plainDir('code');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);

        $response = $this->actingAs($user)->post($this->api('/projects/'.$id.'/resume'), []);
        $response->assertStatus(202, $response->getContent());

        $row = $this->locationRow($id);
        $this->assertFalse((bool) $this->projectRow($id)['paused'], 'resume clears paused');
        $this->assertNotNull($row['check_requested_at'], 'resume sets check_requested_at');
        $this->assertLessThanOrEqual(
            $now->copy()->addSeconds(5)->toDateTimeString(),
            $row['next_check_at'],
            'resume makes the project due now'
        );
        $this->assertSame(1, DB::table('jobs')->count(), 'resume queues a job');

        $this->workQueueOnce(); // runs the check
        $this->assertNotNull($this->locationRow($id)['last_checked_at'], 'resume checks straight away');

        // Idempotent.
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/resume'))->assertStatus(202);
    }

    #[Test]
    public function remove_deletes_the_location_soft_deletes_the_record_and_touches_nothing_on_disk(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it

        $bridge = $this->enableRecordingBridge();
        $before = new DirectorySnapshot($dir);

        $response = $this->actingAs($user)->delete($this->api('/projects/'.$id));
        $response->assertStatus(204, $response->getContent());

        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'remove deletes this node\'s location row');
        $this->assertNotNull($this->projectRow($id)['deleted_at'], 'remove soft-deletes the record');

        $this->actingAs($user)->get($this->api('/projects/'.$id))->assertStatus(404);

        $this->assertSame([], $before->diff(new DirectorySnapshot($dir)), 'remove touches nothing on disk');

        $deletes = array_filter(
            $bridge->payloadsFor('project_portfolio_projects'),
            fn (?array $p) => ($p['tableData']['deleted_at'] ?? null) !== null
        );
        $this->assertNotEmpty($deletes, 'the soft delete is published');
    }

    // ------------------------------------------------------------------

    /** Make the given location (on node A) due (next_check_at in the past, claim free). */
    private function makeDue(string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }
}
