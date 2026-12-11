<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function a_configured_entry_that_is_not_valid_utf8_is_shown_with_replacement_characters(): void
    {
        $root = $this->fixtures->root();
        $code = $this->fixtures->plainDir('code');
        $raw = "{$root}/\xFF\xFEx";
        config(['project-portfolio.allowed_roots' => "{$raw}:{$code}"]);
        $user = $this->makeUser();

        $response = $this->showNodeSettings($user);

        $response->assertStatus(200);
        $this->assertTrue(mb_check_encoding((string) $response->getContent(), 'UTF-8'), 'the body is valid UTF-8');
        $body = $response->json();
        $this->assertSame('configuration', $body['allowed_locations']['source']);
        $shown = "{$root}/\u{FFFD}\u{FFFD}x";
        $this->assertSame([$shown, $code], $this->shownPaths($body), 'each invalid byte shown as U+FFFD; the list keeps working and stays in order');
        $location = $this->shownLocation($body, $shown);
        $this->assertSame(self::LOCATION_KEYS, array_keys($location));
        $this->assertSame(hash('sha256', $raw), $location['key'], 'keyed by the entry in effect, as every other entry is');
        $this->assertSame('not_found', $location['status']);
        $this->assertFalse($location['whole_disk']);
        $this->assertSame(hash('sha256', $code), $this->shownLocation($body, $code)['key']);

        // Asking about either shown key answers the fixed refusal, not an error.
        foreach ([$location['key'], hash('sha256', $code)] as $key) {
            $this->assertNodeSettingRefusal($this->locationRemoval($user, $key), 'configured_locations_unsavable');
        }
        $this->assertSame([], $this->settingsTable(), 'nothing is written');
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

    // ---- PUT and DELETE settings/node/{setting} ----

    /** The configuration every save and reset case starts from (differs from each saved value). */
    private function configureScalars(): void
    {
        config([
            'project-portfolio.pull_enabled'           => true,
            'project-portfolio.pull_interval_minutes'  => 90,
            'project-portfolio.scan_interval_minutes'  => 15,
            'project-portfolio.describe_per_run_limit' => 20,
            'project-portfolio.describe_daily_limit'   => 200,
        ]);
    }

    /** The value each scalar has from configureScalars(). */
    private const CONFIGURED = [
        'pull_enabled'          => true,
        'pull_interval_minutes' => 90,
        'scan_interval_minutes' => 15,
        'requests_per_run'      => 20,
        'requests_per_day'      => 200,
    ];

    /** The expected `{value, source[, min, max]}` of $setting. */
    private static function shown(string $setting, bool|int $value, string $source): array
    {
        $shown = ['value' => $value, 'source' => $source];
        if (isset(self::NUMBER_BOUNDS[$setting])) {
            [$shown['min'], $shown['max']] = self::NUMBER_BOUNDS[$setting];
        }

        return $shown;
    }

    /** @return array<string, array{0: string, 1: mixed, 2: bool|int, 3: bool}> setting, value sent, value saved, configured pulling */
    public static function validSaves(): array
    {
        return [
            'pulling on (configured off)'    => ['pull_enabled', true, true, false],
            'pulling off (configured on)'    => ['pull_enabled', false, false, true],
            'pull interval, integer'         => ['pull_interval_minutes', 120, 120, true],
            'pull interval, digit string'    => ['pull_interval_minutes', '120', 120, true],
            'scan interval, integer'         => ['scan_interval_minutes', 40, 40, true],
            'scan interval, digit string'    => ['scan_interval_minutes', '40', 40, true],
            'requests per run, integer'      => ['requests_per_run', 7, 7, true],
            'requests per run, digit string' => ['requests_per_run', '7', 7, true],
            'requests per day, integer'      => ['requests_per_day', 70, 70, true],
            'requests per day, digit string' => ['requests_per_day', '70', 70, true],
            'pull interval, lowest'          => ['pull_interval_minutes', 60, 60, true],
            'pull interval, highest'         => ['pull_interval_minutes', 525600, 525600, true],
            'scan interval, lowest'          => ['scan_interval_minutes', 1, 1, true],
            'scan interval, highest'         => ['scan_interval_minutes', 525600, 525600, true],
            'scan interval, highest string'  => ['scan_interval_minutes', '525600', 525600, true],
            'requests per run, lowest'       => ['requests_per_run', 0, 0, true],
            'requests per run, highest'      => ['requests_per_run', 1000000, 1000000, true],
            'requests per day, lowest'       => ['requests_per_day', 0, 0, true],
            'requests per day, highest'      => ['requests_per_day', 1000000, 1000000, true],
            'requests per day, zero string'  => ['requests_per_day', '0', 0, true],
        ];
    }

    #[Test]
    #[DataProvider('validSaves')]
    public function a_saved_setting_is_answered_with_the_full_body_and_source_settings(string $setting, mixed $sent, bool|int $saved, bool $configuredPulling): void
    {
        $this->configureScalars();
        config(['project-portfolio.pull_enabled' => $configuredPulling]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $user = $this->makeUser();

        $response = $this->saveSetting($user, $setting, $sent);

        $response->assertStatus(200);
        $body = $response->json();
        $this->assertSame(self::BODY_KEYS, array_keys($body), 'the full settings body');
        $this->assertSame(self::shown($setting, $saved, 'settings'), $body[$setting]);
        $this->assertTrue(Carbon::parse($body['changed_at'])->equalTo(Carbon::now()), 'changed_at is the time of the save');
        foreach (self::SCALAR_REFUSALS as $other => $_) {
            if ($other !== $setting) {
                $this->assertSame('configuration', $body[$other]['source'], "{$other} is not saved by saving {$setting}");
            }
        }
        $this->assertSame('configuration', $body['allowed_locations']['source']);
        $this->assertSame($body, $this->showNodeSettings($user)->assertStatus(200)->json(), 'GET shows what the save answered');

        $row = $this->nodeSettingsRow();
        $this->assertNotNull($row, 'the node\'s row holds the saved value');
        $this->assertSame($saved, is_bool($saved) ? (bool) $row[$setting] : (int) $row[$setting]);
        foreach (self::RESETTABLE as $other) {
            if ($other !== $setting) {
                $this->assertNull($row[$other], "{$other} stays unsaved");
            }
        }
    }

    #[Test]
    public function a_save_changes_only_its_own_setting_and_keeps_the_others_saved(): void
    {
        $this->configureScalars();
        $code = $this->fixtures->plainDir('code');
        $this->saveNodeSettings([
            'allowed_locations'     => [$code],
            'pull_enabled'          => false,
            'pull_interval_minutes' => 120,
            'scan_interval_minutes' => 30,
            'requests_per_run'      => 3,
            'requests_per_day'      => 30,
        ]);
        $before = $this->nodeSettingsRow();

        $this->saveSetting($this->makeUser(), 'scan_interval_minutes', 45)->assertStatus(200);

        $after = $this->nodeSettingsRow();
        $this->assertSame(45, (int) $after['scan_interval_minutes']);
        foreach (['allowed_locations', 'pull_enabled', 'pull_interval_minutes', 'requests_per_run', 'requests_per_day', 'node_id', 'created_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], "{$column} is untouched by the save");
        }
    }

    #[Test]
    public function two_saves_of_different_settings_are_both_kept(): void
    {
        $this->configureScalars();
        $user = $this->makeUser();

        $this->saveSetting($user, 'scan_interval_minutes', 40)->assertStatus(200);
        $this->saveSetting($user, 'requests_per_run', 3)->assertStatus(200);

        $body = $this->showNodeSettings($user)->assertStatus(200)->json();
        $this->assertSame(self::shown('scan_interval_minutes', 40, 'settings'), $body['scan_interval_minutes']);
        $this->assertSame(self::shown('requests_per_run', 3, 'settings'), $body['requests_per_run']);
    }

    /** @return array<string, array{0: string}> */
    public static function resettable(): array
    {
        return array_combine(self::RESETTABLE, array_map(fn (string $s): array => [$s], self::RESETTABLE));
    }

    #[Test]
    #[DataProvider('resettable')]
    public function a_reset_returns_the_setting_to_the_configuration(string $setting): void
    {
        $this->configureScalars();
        $code = $this->fixtures->plainDir('code');
        config(['project-portfolio.allowed_roots' => $code]);
        $saved = [
            'allowed_locations'     => [], // a saved empty list
            'pull_enabled'          => false,
            'pull_interval_minutes' => 120,
            'scan_interval_minutes' => 30,
            'requests_per_run'      => 3,
            'requests_per_day'      => 30,
        ];
        $this->saveNodeSettings($saved);
        $user = $this->makeUser();
        $this->assertSame('settings', $this->showNodeSettings($user)->json($setting.'.source'), 'premise: saved');
        Carbon::setTestNow(Carbon::now()->addMinutes(5)->startOfSecond());

        $response = $this->resetSetting($user, $setting);

        $response->assertStatus(200);
        $body = $response->json();
        $this->assertSame(self::BODY_KEYS, array_keys($body), 'the full settings body');
        if ($setting === 'allowed_locations') {
            $this->assertSame('configuration', $body['allowed_locations']['source']);
            $this->assertSame([$code], $this->shownPaths($body), 'the configured list is in effect again');
        } else {
            $this->assertSame(self::shown($setting, self::CONFIGURED[$setting], 'configuration'), $body[$setting]);
        }
        $this->assertTrue(Carbon::parse($body['changed_at'])->equalTo(Carbon::now()), 'changed_at is the time of the reset');
        $this->assertSame($body, $this->showNodeSettings($user)->assertStatus(200)->json(), 'GET shows what the reset answered');

        $row = $this->nodeSettingsRow();
        $this->assertNull($row[$setting], 'the saved value is cleared');
        foreach (self::RESETTABLE as $other) {
            if ($other !== $setting) {
                $this->assertNotNull($row[$other], "{$other} stays saved");
                $this->assertSame('settings', $body[$other]['source'], "{$other} is still shown as saved");
            }
        }
        $this->assertSame($setting === 'allowed_locations' ? null : [], $this->savedLocations(), 'the saved empty list is kept, or cleared by its own reset');
    }

    #[Test]
    #[DataProvider('resettable')]
    public function resetting_an_unsaved_setting_succeeds_and_changes_only_changed_at(string $setting): void
    {
        $this->configureScalars();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $other = $setting === 'requests_per_day' ? 'requests_per_run' : 'requests_per_day';
        $this->saveNodeSettings([$other => 9]);
        $before = $this->nodeSettingsRow();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));

        $response = $this->resetSetting($this->makeUser(), $setting);

        $response->assertStatus(200);
        $this->assertSame(9, $response->json($other.'.value'), 'the other saved setting is kept');
        $after = $this->nodeSettingsRow();
        $this->assertTrue(Carbon::parse($after['changed_at'])->equalTo(Carbon::now()), 'changed_at moves to the reset');
        $this->assertTrue(Carbon::parse($response->json('changed_at'))->equalTo(Carbon::now()));
        unset($before['changed_at'], $before['updated_at'], $after['changed_at'], $after['updated_at']);
        $this->assertSame($before, $after, 'nothing but changed_at (and updated_at) changes');
    }

    #[Test]
    public function any_signed_in_user_saves_and_resets_a_setting_another_user_saved(): void
    {
        $this->configureScalars();
        $first = $this->makeUser();
        $second = $this->makeUser();

        $this->saveSetting($first, 'scan_interval_minutes', 40)->assertStatus(200);

        $saved = $this->saveSetting($second, 'scan_interval_minutes', 50);
        $saved->assertStatus(200);
        $this->assertSame(self::shown('scan_interval_minutes', 50, 'settings'), $saved->json('scan_interval_minutes'));
        $this->assertSame(50, $this->showNodeSettings($first)->json('scan_interval_minutes.value'), 'the node has one set');

        $this->saveSetting($first, 'requests_per_run', 4)->assertStatus(200);
        $reset = $this->resetSetting($second, 'requests_per_run');
        $reset->assertStatus(200);
        $this->assertSame(self::shown('requests_per_run', 20, 'configuration'), $reset->json('requests_per_run'));
        $this->assertNull($this->nodeSettingsRow()['requests_per_run']);
    }

    #[Test]
    public function without_sign_in_no_setting_is_saved_or_reset(): void
    {
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();
        $bad = ['Authorization' => 'Bearer not-a-real-token'];

        $requests = [
            'PUT, no token'         => fn () => $this->putJson($this->api('/settings/node/scan_interval_minutes'), ['value' => 30]),
            'PUT, invalid token'    => fn () => $this->withHeaders($bad)->putJson($this->api('/settings/node/scan_interval_minutes'), ['value' => 30]),
            'DELETE, no token'      => fn () => $this->deleteJson($this->api('/settings/node/scan_interval_minutes')),
            'DELETE, invalid token' => fn () => $this->withHeaders($bad)->deleteJson($this->api('/settings/node/scan_interval_minutes')),
        ];
        foreach ($requests as $label => $send) {
            $response = $send();
            $this->assertSame(401, $response->status(), $label.': '.$response->getContent());
            $this->assertSame($before, $this->settingsTable(), $label.': nothing written');
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    public function a_save_a_reset_and_an_add_publish_nothing(): void
    {
        $this->configureScalars();
        $code = $this->fixtures->plainDir('code');
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $this->saveSetting($user, 'scan_interval_minutes', 40)->assertStatus(200);
        $this->saveSetting($user, 'pull_enabled', false)->assertStatus(200);
        $this->resetSetting($user, 'scan_interval_minutes')->assertStatus(200);
        $this->addLocation($user, ['path' => $code])->assertStatus(200);

        $this->assertSame([], $bridge->published, 'node settings are never shared with other nodes');
        $this->assertSame('settings', $this->showNodeSettings($user)->json('pull_enabled.source'), 'premise: the save happened');
    }
}
