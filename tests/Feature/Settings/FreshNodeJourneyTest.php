<?php

namespace Tests\Feature\Settings;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * A node with no portfolio configuration becomes usable from the screens
 * alone: Settings shows no allowed location, adding a project is refused
 * with the sentence that points at Settings, a location is added on the
 * Settings screen, a project under it is added and checked (when added and again by the scan),
 * and a project outside it is refused with the sentence that points at
 * the list.
 */
class FreshNodeJourneyTest extends TestCase
{
    use NodeSettingsBodies;
    use ScanChecks;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        config([
            'project-portfolio.allowed_roots'         => '',
            'project-portfolio.scan_interval_minutes' => 15,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_fresh_node_is_set_up_from_the_settings_screen(): void
    {
        $code = $this->fixtures->plainDir('code');
        $project = $this->fixtures->plainDir('code/alpha');
        $outside = $this->fixtures->plainDir('outside');
        $user = $this->makeUser();

        // Settings: nothing allowed, from the node's configuration.
        $settings = $this->showNodeSettings($user)->assertStatus(200)->json();
        $this->assertSame(['source' => 'configuration', 'max' => 100, 'locations' => []], $settings['allowed_locations']);
        $this->assertFalse($this->actingAs($user)->getJson($this->api('/projects'))->json('meta.adding_enabled'));

        // Adding a project is refused, pointing at Settings.
        $refused = $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $project])->assertStatus(422);
        $this->assertSame(['reason' => 'no_allowed_locations', 'message' => self::NEW_NO_ALLOWED_LOCATIONS], $refused->json());
        $this->assertSame(0, DB::table('project_portfolio_projects')->count());

        // Add the location on the Settings screen.
        $added = $this->addLocation($user, ['path' => $code])->assertStatus(200)->json();
        $this->assertSame('settings', $added['allowed_locations']['source']);
        $this->assertSame('directory', $this->shownLocation($added, $code)['status']);
        $this->assertTrue($this->actingAs($user)->getJson($this->api('/projects'))->json('meta.adding_enabled'));

        // A project under it is added and checked.
        $id = $this->add($project, $user);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $first = $this->locationRow($id);
        $this->assertNotNull($first['last_checked_at'], 'the project is checked');
        $this->assertNull($first['error_code'], 'the check is allowed by the saved location');

        // The scan checks it again when it is due.
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->assertSame(0, $this->runScan());
        $second = $this->locationRow($id);
        $this->assertTrue(Carbon::parse($second['last_checked_at'])->greaterThan(Carbon::parse($first['last_checked_at'])), 'checked again by the scan');
        $this->assertNull($second['error_code']);

        // A project outside it is refused, pointing at the list.
        $outsideRefusal = $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $outside])->assertStatus(422);
        $this->assertSame(['reason' => 'outside_allowed', 'message' => self::NEW_OUTSIDE_ALLOWED], $outsideRefusal->json());
        $this->assertSame(1, DB::table('project_portfolio_projects')->count());
    }
}
