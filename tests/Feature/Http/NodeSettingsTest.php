<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Support\ProjectFixtures;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * GET settings/node: this node's six portfolio settings as they are in
 * effect, each with its source (saved on this screen, or the node's
 * configuration), the allowed locations with their status on this node,
 * and when anything was last changed. Reading writes nothing and does not
 * depend on the assistant being installed. Without sign-in nothing is
 * answered and nothing is written.
 */
class NodeSettingsTest extends TestCase
{
    use NodeSettingsBodies;
    use SavesNodeSettings;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function the_body_has_exactly_the_api_keys(): void
    {
        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(self::BODY_KEYS, array_keys($body));
        $this->assertSame(self::LOCATIONS_KEYS, array_keys($body['allowed_locations']));
        $this->assertSame(self::FLAG_KEYS, array_keys($body['pull_enabled']));
        foreach (['pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day'] as $name) {
            $this->assertSame(self::NUMBER_KEYS, array_keys($body[$name]), $name);
        }
    }

    #[Test]
    public function with_no_configuration_the_built_in_defaults_are_shown_from_configuration(): void
    {
        config([
            'project-portfolio.allowed_roots'          => '',
            'project-portfolio.pull_enabled'           => null,
            'project-portfolio.pull_interval_minutes'  => null,
            'project-portfolio.scan_interval_minutes'  => 15,
            'project-portfolio.describe_per_run_limit' => 20,
            'project-portfolio.describe_daily_limit'   => 200,
        ]);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertTrue($body['node_configured']);
        $this->assertNull($body['setup_sentence']);
        $this->assertNull($body['changed_at'], 'nothing was ever changed');
        $this->assertSame(['source' => 'configuration', 'max' => 100, 'locations' => []], $body['allowed_locations']);
        $this->assertSame(['value' => true, 'source' => 'configuration'], $body['pull_enabled']);
        $this->assertSame(['value' => 60, 'source' => 'configuration', 'min' => 60, 'max' => 525600], $body['pull_interval_minutes']);
        $this->assertSame(['value' => 15, 'source' => 'configuration', 'min' => 1, 'max' => 525600], $body['scan_interval_minutes']);
        $this->assertSame(['value' => 20, 'source' => 'configuration', 'min' => 0, 'max' => 1000000], $body['requests_per_run']);
        $this->assertSame(['value' => 200, 'source' => 'configuration', 'min' => 0, 'max' => 1000000], $body['requests_per_day']);
    }

    #[Test]
    public function configuration_values_are_shown_with_source_configuration(): void
    {
        $code = $this->fixtures->plainDir('code');
        config([
            'project-portfolio.allowed_roots'          => $code,
            'project-portfolio.pull_enabled'           => 'off',
            'project-portfolio.pull_interval_minutes'  => '90',
            'project-portfolio.scan_interval_minutes'  => '30',
            'project-portfolio.describe_per_run_limit' => '7',
            'project-portfolio.describe_daily_limit'   => '77',
        ]);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame('configuration', $body['allowed_locations']['source']);
        $this->assertSame([$code], $this->shownPaths($body));
        $this->assertSame(['value' => false, 'source' => 'configuration'], $body['pull_enabled']);
        $this->assertSame(90, $body['pull_interval_minutes']['value']);
        $this->assertSame(30, $body['scan_interval_minutes']['value']);
        $this->assertSame(7, $body['requests_per_run']['value']);
        $this->assertSame(77, $body['requests_per_day']['value']);
        foreach (['pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day'] as $name) {
            $this->assertSame('configuration', $body[$name]['source'], $name);
        }
    }

    #[Test]
    public function an_environment_pull_interval_below_the_floor_is_shown_as_used(): void
    {
        config(['project-portfolio.pull_interval_minutes' => '30']);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(['value' => 60, 'source' => 'configuration', 'min' => 60, 'max' => 525600], $body['pull_interval_minutes']);
    }

    #[Test]
    public function saved_values_are_shown_with_source_settings_and_the_time_of_the_change(): void
    {
        $code = $this->fixtures->plainDir('code');
        $saved = $this->fixtures->plainDir('saved');
        config([
            'project-portfolio.allowed_roots'          => $code,
            'project-portfolio.pull_enabled'           => true,
            'project-portfolio.pull_interval_minutes'  => 60,
            'project-portfolio.scan_interval_minutes'  => 15,
            'project-portfolio.describe_per_run_limit' => 20,
            'project-portfolio.describe_daily_limit'   => 200,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $this->saveNodeSettings([
            'allowed_locations'     => [$saved],
            'pull_enabled'          => false,
            'pull_interval_minutes' => 120,
            'scan_interval_minutes' => 5,
            'requests_per_run'      => 0,
            'requests_per_day'      => 1000000,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00', 'UTC'));

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame('settings', $body['allowed_locations']['source']);
        $this->assertSame([$saved], $this->shownPaths($body), 'only the saved list, not the configured one');
        $this->assertSame(['value' => false, 'source' => 'settings'], $body['pull_enabled']);
        $this->assertSame(['value' => 120, 'source' => 'settings', 'min' => 60, 'max' => 525600], $body['pull_interval_minutes']);
        $this->assertSame(['value' => 5, 'source' => 'settings', 'min' => 1, 'max' => 525600], $body['scan_interval_minutes']);
        $this->assertSame(['value' => 0, 'source' => 'settings', 'min' => 0, 'max' => 1000000], $body['requests_per_run']);
        $this->assertSame(['value' => 1000000, 'source' => 'settings', 'min' => 0, 'max' => 1000000], $body['requests_per_day']);
        $this->assertNotNull($body['changed_at']);
        $this->assertTrue(
            Carbon::parse($body['changed_at'])->equalTo(Carbon::parse('2026-12-10 09:00:00', 'UTC')),
            'changed_at is the time of the last change, not of the read',
        );
    }

    #[Test]
    public function saved_and_configured_values_mix_per_setting(): void
    {
        $code = $this->fixtures->plainDir('code');
        config([
            'project-portfolio.allowed_roots'          => $code,
            'project-portfolio.scan_interval_minutes'  => 15,
            'project-portfolio.describe_per_run_limit' => 20,
        ]);
        $this->saveNodeSettings(['scan_interval_minutes' => 45]);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(['value' => 45, 'source' => 'settings', 'min' => 1, 'max' => 525600], $body['scan_interval_minutes']);
        $this->assertSame(['value' => 20, 'source' => 'configuration', 'min' => 0, 'max' => 1000000], $body['requests_per_run']);
        $this->assertSame('configuration', $body['allowed_locations']['source']);
        $this->assertSame([$code], $this->shownPaths($body));
    }

    #[Test]
    public function a_saved_value_failing_its_read_rule_is_shown_from_configuration(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 15]);
        $this->saveNodeSettings(['scan_interval_minutes' => 0, 'allowed_locations' => '{not a list']);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(['value' => 15, 'source' => 'configuration', 'min' => 1, 'max' => 525600], $body['scan_interval_minutes']);
        $this->assertSame('configuration', $body['allowed_locations']['source']);
    }

    #[Test]
    public function each_location_shows_its_key_path_status_and_whole_disk(): void
    {
        $dir = $this->fixtures->plainDir('present');
        $missing = $this->fixtures->root().'/not-there';
        $file = $this->fixtures->root().'/a-file';
        file_put_contents($file, 'x');
        $toRoot = $this->fixtures->root().'/to-root';
        symlink('/', $toRoot);
        $this->saveAllowedLocations($dir, $missing, $file, '/', $toRoot);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame([$dir, $missing, $file, '/', $toRoot], $this->shownPaths($body), 'the saved list in order');
        $expected = [
            $dir     => ['directory', false],
            $missing => ['not_found', false],
            $file    => ['not_directory', false],
            '/'      => ['directory', true],
            $toRoot  => ['directory', true],
        ];
        foreach ($expected as $path => [$status, $wholeDisk]) {
            $location = $this->shownLocation($body, $path);
            $this->assertNotNull($location, $path);
            $this->assertSame(self::LOCATION_KEYS, array_keys($location));
            $this->assertSame(hash('sha256', $path), $location['key'], 'the key is the sha256 of the entry as shown');
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $location['key']);
            $this->assertSame($status, $location['status'], $path);
            $this->assertSame($wholeDisk, $location['whole_disk'], $path);
        }
    }

    #[Test]
    public function a_location_status_is_judged_now(): void
    {
        $later = $this->fixtures->root().'/later';
        $this->saveAllowedLocations($later);
        $user = $this->makeUser();

        $this->assertSame('not_found', $this->shownLocation($this->showNodeSettings($user)->assertStatus(200)->json(), $later)['status']);

        mkdir($later);

        $this->assertSame('directory', $this->shownLocation($this->showNodeSettings($user)->assertStatus(200)->json(), $later)['status']);
    }

    #[Test]
    public function a_configured_list_is_shown_normalised_and_without_relative_or_empty_entries(): void
    {
        $a = $this->fixtures->plainDir('a');
        $ab = $this->fixtures->plainDir('a/b');
        config(['project-portfolio.allowed_roots' => "{$a}/:{$a}//b:{$a}:relative/dir::  :{$ab}/"]);

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame('configuration', $body['allowed_locations']['source']);
        $this->assertSame([$a, $ab], $this->shownPaths($body), 'slashes collapsed, trailing slash dropped, duplicates shown once, relative and empty dropped');
        $this->assertSame(hash('sha256', $a), $this->shownLocation($body, $a)['key'], 'the key of /a/ is the key of /a as shown');
        $this->assertSame(hash('sha256', $ab), $this->shownLocation($body, $ab)['key']);
    }

    #[Test]
    public function reading_the_settings_writes_nothing(): void
    {
        $user = $this->makeUser();

        $this->showNodeSettings($user)->assertStatus(200);
        $this->assertSame([], $this->settingsTable(), 'no row is created by a read');

        $this->saveNodeSettings(['scan_interval_minutes' => 20, 'allowed_locations' => [$this->fixtures->plainDir('code')]]);
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addHour());

        $this->showNodeSettings($user)->assertStatus(200);
        $this->assertSame($before, $this->settingsTable(), 'a saved row is not touched by a read');
    }

    #[Test]
    public function the_settings_are_shown_when_the_assistant_is_not_installed(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 25]);
        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertFalse($this->app->bound(OneShotModelRequests::class), 'premise: the assistant is not installed');

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(self::BODY_KEYS, array_keys($body));
        $this->assertSame(25, $body['scan_interval_minutes']['value']);
    }

    #[Test]
    public function any_signed_in_user_sees_the_nodes_one_set_of_settings(): void
    {
        $this->saveNodeSettings(['requests_per_day' => 9]);

        $first = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();
        $second = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(9, $first['requests_per_day']['value']);
        $this->assertSame($first, $second);
    }

    #[Test]
    public function without_sign_in_nothing_is_answered_and_nothing_is_written(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();

        $requests = [
            'GET, no token'       => fn () => $this->getJson($this->api('/settings/node')),
            'GET, invalid token'  => fn () => $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->getJson($this->api('/settings/node')),
            'POST, no token'      => fn () => $this->postJson($this->api('/settings/node/allowed-locations'), ['path' => $code]),
            'POST, invalid token' => fn () => $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])
                ->postJson($this->api('/settings/node/allowed-locations'), ['path' => $code]),
        ];
        foreach ($requests as $label => $send) {
            $response = $send();
            $this->assertSame(401, $response->status(), $label.': '.$response->getContent());
            $this->assertSame($before, $this->settingsTable(), $label.': nothing written');
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }
}
