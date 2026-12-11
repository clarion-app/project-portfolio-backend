<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * GET settings/node/allowed-locations/{key}/removal: how many of this
 * node's projects only this allowed location allows, asked before it is
 * removed. It counts the live projects held on this node, every user's,
 * paused or not, whose directory lies under this location and under no
 * other location left in the list in effect. It answers the number only
 * and writes nothing.
 */
class RemovalImpactTest extends TestCase
{
    use NodeSettingsBodies;
    use SavesNodeSettings;
    use ScanChecks;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function it_counts_the_projects_under_this_location_and_under_no_other(): void
    {
        $code = $this->fixtures->plainDir('code');
        $team = $this->fixtures->plainDir('code/team');
        $other = $this->fixtures->plainDir('other');
        $this->saveAllowedLocations($code, $team, $other);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);
        $this->add($this->fixtures->plainDir('code/beta'), $user);
        $this->add($this->fixtures->plainDir('code/team/gamma'), $user);
        $this->add($this->fixtures->plainDir('other/delta'), $user);

        $this->assertSame(2, $this->affected($user, $code), 'alpha and beta; gamma stays allowed by code/team');
        $this->assertSame(0, $this->affected($user, $team), 'gamma stays allowed by code');
        $this->assertSame(1, $this->affected($user, $other), 'delta');
    }

    #[Test]
    public function the_body_is_exactly_the_key_and_the_count(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);

        $response = $this->locationRemoval($user, self::keyOf($code));

        $response->assertStatus(200);
        $this->assertSame(['key' => self::keyOf($code), 'affected_projects' => 1], $response->json(), 'the number only: no project, name, path or user');
    }

    #[Test]
    public function it_counts_every_users_projects_held_on_this_node(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $first = $this->makeUser();
        $second = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $first);
        $this->add($this->fixtures->plainDir('code/beta'), $second);
        $this->add($this->fixtures->plainDir('code/gamma'), $second);

        $this->assertSame(3, $this->affected($first, $code), 'asked by the first user');
        $this->assertSame(3, $this->affected($this->makeUser(), $code), 'asked by a user with no project');
    }

    #[Test]
    public function it_ignores_projects_held_on_another_node(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->allowRoots($code);
        $user = $this->makeUser();
        $this->asNode(self::NODE_B);
        $elsewhere = $this->add($this->fixtures->plainDir('code/on-b'), $user);
        $this->asNode(self::NODE_A);
        $this->saveAllowedLocations($code);
        $this->add($this->fixtures->plainDir('code/on-a'), $user);
        $this->assertSame(self::NODE_B, $this->projectRow($elsewhere)['node_id'], 'premise: held on node B');

        $this->assertSame(1, $this->affected($user, $code), 'only the project held on this node');
    }

    #[Test]
    public function a_location_not_found_on_this_node_counts_nothing(): void
    {
        $code = $this->fixtures->plainDir('code');
        $missing = $this->fixtures->root().'/not-there';
        $this->saveAllowedLocations($code, $missing);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);

        $this->assertSame(0, $this->affected($user, $missing));
    }

    #[Test]
    public function a_location_written_through_a_link_counts_the_projects_beneath_its_target(): void
    {
        $real = $this->fixtures->plainDir('real');
        $link = $this->fixtures->symlink($this->fixtures->root(), 'linked', $real);
        $other = $this->fixtures->plainDir('other');
        $this->saveAllowedLocations($link, $other);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('real/alpha'), $user);
        $this->add($this->fixtures->plainDir('other/beta'), $user);

        $this->assertSame(1, $this->affected($user, $link));
    }

    #[Test]
    public function a_configuration_sourced_list_counts_against_the_configured_list(): void
    {
        $code = $this->fixtures->plainDir('code');
        $team = $this->fixtures->plainDir('code/team');
        $other = $this->fixtures->plainDir('other');
        config(['project-portfolio.allowed_roots' => "{$code}/:{$team}:{$other}"]);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);
        $this->add($this->fixtures->plainDir('code/team/beta'), $user);
        $key = $this->shownLocation($this->showNodeSettings($user)->assertStatus(200)->json(), $code)['key'];

        $this->assertSame(1, $this->countByKey($user, $key), 'the key shown for the configured "/code/" entry');
        $this->assertNull($this->savedLocations(), 'counting copies nothing');
        $this->assertSame([], $this->settingsTable(), 'counting creates no settings row');
    }

    #[Test]
    #[DataProvider('unreadableSavedLists')]
    public function a_saved_list_failing_its_read_rule_counts_against_the_configured_list(string $saved): void
    {
        $code = $this->fixtures->plainDir('code');
        $other = $this->fixtures->plainDir('other');
        config(['project-portfolio.allowed_roots' => "{$code}:{$other}"]);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);
        $this->add($this->fixtures->plainDir('other/beta'), $user);
        $this->saveNodeSettings(['allowed_locations' => $saved]);

        $this->assertSame(1, $this->affected($user, $code), 'counted against the configured list the screen shows');
    }

    /** @return array<string, array{0: string}> */
    public static function unreadableSavedLists(): array
    {
        return [
            'malformed JSON'   => ['["/srv/code"'],
            'a relative entry' => ['["relative/entry"]'],
        ];
    }

    #[Test]
    public function a_paused_project_is_counted(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $user = $this->makeUser();
        $paused = $this->add($this->fixtures->plainDir('code/alpha'), $user);
        $this->add($this->fixtures->plainDir('code/beta'), $user);
        $this->actingAs($user)->post($this->api('/projects/'.$paused.'/pause'))->assertStatus(200);
        $this->assertTrue((bool) $this->projectRow($paused)['paused'], 'premise: paused');

        $this->assertSame(2, $this->affected($user, $code), 'refused at its next check once resumed, so it is affected');
    }

    #[Test]
    public function a_removed_project_is_not_counted(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->allowRoots($code);
        $this->saveAllowedLocations($code);
        $user = $this->makeUser();
        $removed = $this->add($this->fixtures->plainDir('code/alpha'), $user);
        $this->add($this->fixtures->plainDir('code/beta'), $user);
        // Removed on another node: the record is trashed, and this node's
        // location row is still there until this node notices.
        $this->asNode(self::NODE_B);
        $this->actingAs($user)->delete($this->api('/projects/'.$removed))->assertStatus(204);
        $this->asNode(self::NODE_A);
        $this->assertNotNull($this->projectRow($removed)['deleted_at'], 'premise: the record is trashed');
        $this->assertNotNull($this->locationRow($removed), 'premise: this node\'s location row is still there');

        $this->assertSame(1, $this->affected($user, $code));
    }

    #[Test]
    public function counting_writes_nothing(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);
        $settings = $this->settingsTable();
        $projects = DB::table('project_portfolio_projects')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $locations = DB::table('project_portfolio_locations')->orderBy('project_id')->get()->map(fn ($r) => (array) $r)->all();
        $jobs = DB::table('jobs')->count();
        Carbon::setTestNow(Carbon::now()->addHour());

        $this->assertSame(1, $this->affected($user, $code));

        $this->assertSame($settings, $this->settingsTable(), 'the settings are unchanged');
        $this->assertSame($projects, DB::table('project_portfolio_projects')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($locations, DB::table('project_portfolio_locations')->orderBy('project_id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($jobs, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    public function a_key_that_is_not_listed_is_refused(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $user = $this->makeUser();
        $this->add($this->fixtures->plainDir('code/alpha'), $user);

        $this->assertNodeSettingRefusal($this->locationRemoval($user, self::keyOf($code.'/alpha')), 'location_not_listed');
    }

    private function affected(User $user, string $entry): int
    {
        return $this->countByKey($user, self::keyOf($entry));
    }

    private function countByKey(User $user, string $key): int
    {
        $response = $this->locationRemoval($user, $key);
        $response->assertStatus(200);
        $this->assertSame(['key', 'affected_projects'], array_keys($response->json()), 'the body is exactly {key, affected_projects}');
        $this->assertSame($key, $response->json('key'));

        return $response->json('affected_projects');
    }
}
