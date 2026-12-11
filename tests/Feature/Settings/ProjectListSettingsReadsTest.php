<?php

namespace Tests\Feature\Settings;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * The project list reads the node's settings (whether adding is enabled,
 * each project's pulling and next check come from them) the same number
 * of times however many projects it lists: one snapshot per request, not
 * one read per project.
 */
class ProjectListSettingsReadsTest extends TestCase
{
    use ScanChecks;
    use SavesNodeSettings;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function listing_two_or_six_projects_reads_the_settings_the_same_number_of_times(): void
    {
        $this->saveNodeSettings(['scan_interval_minutes' => 30, 'pull_enabled' => true]);
        $two = $this->ownerOf(2, 'two');
        $six = $this->ownerOf(6, 'six');

        $readsForTwo = $this->settingsReadsListing($two, 2);
        $readsForSix = $this->settingsReadsListing($six, 6);

        $this->assertGreaterThan(0, $readsForTwo, 'the list reads the node\'s settings');
        $this->assertSame($readsForTwo, $readsForSix, 'the same number of settings reads for 2 and for 6 projects');
    }

    /** A user owning $count checked git projects (a git project shows its pulling). */
    private function ownerOf(int $count, string $prefix): User
    {
        $user = $this->makeUser();
        for ($i = 0; $i < $count; $i++) {
            $this->addAndCheck($this->fixtures->gitRepo($prefix.'-'.$i), $user);
        }

        return $user;
    }

    /** GET /projects as $user (which must list $expected projects); the number of queries naming the settings table. */
    private function settingsReadsListing(User $user, int $expected): int
    {
        $queries = [];
        DB::listen(static function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });

        $response = $this->actingAs($user)->getJson($this->api('/projects'));
        $response->assertStatus(200);
        $this->assertCount($expected, $response->json('data'));
        $this->assertNotNull($response->json('data.0.pull'), 'premise: the projects show their pulling');

        $reads = count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'project_portfolio_node_settings')));

        return $reads;
    }
}
