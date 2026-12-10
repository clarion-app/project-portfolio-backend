<?php

namespace Tests\Unit\Settings;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Models\NodeSetting;
use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;
use ClarionApp\ProjectPortfolio\Settings\EffectiveSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Settings\SettingSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The settings in effect, read through the real resolver on the fast
 * suite's table.
 *
 * For each of the six settings: a saved value that passes its read rule
 * wins (source settings); a saved value that fails it is ignored as a
 * whole (source configuration); with nothing saved the configuration is
 * read exactly as before this table existed; with no configuration the
 * built-in defaults apply. Nothing is cached: every current() reads the
 * row again, and forRequest() keeps one snapshot for one request only.
 */
class EffectiveSettingsTest extends TestCase
{
    private const TABLE = 'project_portfolio_node_settings';

    /** The configuration every case starts from: each value differs from every saved value used below. */
    private const CONFIGURED = [
        'allowed_roots'          => '/srv/configured',
        'pull_enabled'           => true,
        'pull_interval_minutes'  => 90,
        'scan_interval_minutes'  => 25,
        'describe_per_run_limit' => 11,
        'describe_daily_limit'   => 111,
    ];

    private ?string $base = null;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::CONFIGURED as $key => $value) {
            config(['project-portfolio.'.$key => $value]);
        }
    }

    #[After]
    protected function cleanUp(): void
    {
        if ($this->base !== null && is_dir($this->base)) {
            @rmdir($this->base.'/dir/inner');
            @rmdir($this->base.'/dir');
            @rmdir($this->base);
        }
    }

    private function save(array $columns, string $nodeId = self::NODE_A): void
    {
        DB::table(self::TABLE)->insert($columns + [
            'node_id'    => $nodeId,
            'changed_at' => '2026-12-10 10:00:00',
            'created_at' => '2026-12-10 10:00:00',
            'updated_at' => '2026-12-10 10:00:00',
        ]);
    }

    /** All six saved with valid values that differ from the configuration. */
    private static function allSaved(): array
    {
        return [
            'allowed_locations'     => '["/srv/one","/srv/two"]',
            'pull_enabled'          => 0,
            'pull_interval_minutes' => 120,
            'scan_interval_minutes' => 30,
            'requests_per_run'      => 5,
            'requests_per_day'      => 7,
        ];
    }

    private function assertAllConfigured(EffectiveSettings $s): void
    {
        $this->assertSame(['/srv/configured'], $s->allowedLocations);
        $this->assertSame(SettingSource::Configuration, $s->allowedLocationsSource);
        $this->assertTrue($s->pullEnabled);
        $this->assertSame(SettingSource::Configuration, $s->pullEnabledSource);
        $this->assertSame(90, $s->pullIntervalMinutes);
        $this->assertSame(SettingSource::Configuration, $s->pullIntervalSource);
        $this->assertSame(25, $s->scanIntervalMinutes);
        $this->assertSame(SettingSource::Configuration, $s->scanIntervalSource);
        $this->assertSame(11, $s->requestsPerRun);
        $this->assertSame(SettingSource::Configuration, $s->requestsPerRunSource);
        $this->assertSame(111, $s->requestsPerDay);
        $this->assertSame(SettingSource::Configuration, $s->requestsPerDaySource);
    }

    // --- saved values win ---

    #[Test]
    public function each_valid_saved_value_wins_with_source_settings(): void
    {
        $this->save(self::allSaved());

        $s = NodeSettings::current();

        $this->assertSame(self::NODE_A, $s->nodeId);
        $this->assertSame(['/srv/one', '/srv/two'], $s->allowedLocations);
        $this->assertSame(SettingSource::Settings, $s->allowedLocationsSource);
        $this->assertFalse($s->pullEnabled);
        $this->assertSame(SettingSource::Settings, $s->pullEnabledSource);
        $this->assertSame(120, $s->pullIntervalMinutes);
        $this->assertSame(SettingSource::Settings, $s->pullIntervalSource);
        $this->assertSame(30, $s->scanIntervalMinutes);
        $this->assertSame(SettingSource::Settings, $s->scanIntervalSource);
        $this->assertSame(5, $s->requestsPerRun);
        $this->assertSame(SettingSource::Settings, $s->requestsPerRunSource);
        $this->assertSame(7, $s->requestsPerDay);
        $this->assertSame(SettingSource::Settings, $s->requestsPerDaySource);
    }

    #[Test]
    public function saved_pulling_on_wins_over_configured_off(): void
    {
        config(['project-portfolio.pull_enabled' => 'off']);
        $this->save(['pull_enabled' => 1]);

        $s = NodeSettings::current();

        $this->assertTrue($s->pullEnabled);
        $this->assertSame(SettingSource::Settings, $s->pullEnabledSource);
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> column, boundary value, property */
    public static function savedBoundaries(): array
    {
        return [
            'pull interval 60'      => ['pull_interval_minutes', 60, 'pullIntervalMinutes'],
            'pull interval 525,600' => ['pull_interval_minutes', 525600, 'pullIntervalMinutes'],
            'scan interval 1'       => ['scan_interval_minutes', 1, 'scanIntervalMinutes'],
            'scan interval 525,600' => ['scan_interval_minutes', 525600, 'scanIntervalMinutes'],
            'per run 0'             => ['requests_per_run', 0, 'requestsPerRun'],
            'per run 1,000,000'     => ['requests_per_run', 1000000, 'requestsPerRun'],
            'per day 0'             => ['requests_per_day', 0, 'requestsPerDay'],
            'per day 1,000,000'     => ['requests_per_day', 1000000, 'requestsPerDay'],
        ];
    }

    #[Test]
    #[DataProvider('savedBoundaries')]
    public function a_saved_value_on_its_bound_is_in_effect(string $column, int $value, string $property): void
    {
        $this->save([$column => $value]);

        $this->assertSame($value, NodeSettings::current()->{$property});
    }

    #[Test]
    public function a_saved_empty_list_allows_nothing_and_is_source_settings(): void
    {
        $this->save(['allowed_locations' => '[]']);

        $s = NodeSettings::current();

        $this->assertSame([], $s->allowedLocations);
        $this->assertSame(SettingSource::Settings, $s->allowedLocationsSource);
    }

    #[Test]
    public function saved_locations_are_kept_in_their_saved_order(): void
    {
        $this->save(['allowed_locations' => '["/srv/z","/srv/a","/","/srv/m/./n"]']);

        $s = NodeSettings::current();

        $this->assertSame(['/srv/z', '/srv/a', '/', '/srv/m/./n'], $s->allowedLocations, 'a dot segment passes the read rule');
        $this->assertSame(SettingSource::Settings, $s->allowedLocationsSource);
    }

    // --- saved values failing their read rule are ignored as a whole ---

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function invalidSaved(): array
    {
        $tooMany = json_encode(array_map(fn (int $i) => '/srv/p'.$i, range(1, 101)));

        return [
            'pull interval 59'            => ['pull_interval_minutes', 59],
            'pull interval 525,601'       => ['pull_interval_minutes', 525601],
            'scan interval 0'             => ['scan_interval_minutes', 0],
            'scan interval 525,601'       => ['scan_interval_minutes', 525601],
            'per run -1'                  => ['requests_per_run', -1],
            'per run 1,000,001'           => ['requests_per_run', 1000001],
            'per day -1'                  => ['requests_per_day', -1],
            'per day 1,000,001'           => ['requests_per_day', 1000001],
            'pulling 2'                   => ['pull_enabled', 2],
            'locations malformed JSON'    => ['allowed_locations', '["/srv/one",'],
            'locations not a list'        => ['allowed_locations', '{"a":"/srv/one"}'],
            'locations a JSON string'     => ['allowed_locations', '"/srv/one"'],
            'locations a non-string entry'=> ['allowed_locations', '["/srv/one",5]'],
            'locations a relative entry'  => ['allowed_locations', '["/srv/one","srv/two"]'],
            'locations a control character' => ['allowed_locations', '["/srv/one","/srv/t\u0001wo"]'],
            'locations an entry over 4,096 bytes' => ['allowed_locations', json_encode(['/srv/one', '/'.str_repeat('a', 4096)])],
            'locations 101 entries'       => ['allowed_locations', $tooMany],
            'locations a duplicate'       => ['allowed_locations', '["/srv/one","/srv/two","/srv/one"]'],
        ];
    }

    #[Test]
    #[DataProvider('invalidSaved')]
    public function a_saved_value_failing_its_read_rule_is_ignored_and_the_others_still_apply(string $column, mixed $value): void
    {
        $this->save([$column => $value] + self::allSaved());

        $s = NodeSettings::current();

        $expected = [
            'allowed_locations'     => [['/srv/one', '/srv/two'], ['/srv/configured'], 'allowedLocations', 'allowedLocationsSource'],
            'pull_enabled'          => [false, true, 'pullEnabled', 'pullEnabledSource'],
            'pull_interval_minutes' => [120, 90, 'pullIntervalMinutes', 'pullIntervalSource'],
            'scan_interval_minutes' => [30, 25, 'scanIntervalMinutes', 'scanIntervalSource'],
            'requests_per_run'      => [5, 11, 'requestsPerRun', 'requestsPerRunSource'],
            'requests_per_day'      => [7, 111, 'requestsPerDay', 'requestsPerDaySource'],
        ];

        foreach ($expected as $name => [$saved, $configured, $property, $sourceProperty]) {
            if ($name === $column) {
                $this->assertSame($configured, $s->{$property}, "{$name}: the invalid saved value is ignored");
                $this->assertSame(SettingSource::Configuration, $s->{$sourceProperty}, "{$name}: source configuration");
            } else {
                $this->assertSame($saved, $s->{$property}, "{$name}: still the saved value");
                $this->assertSame(SettingSource::Settings, $s->{$sourceProperty}, "{$name}: still source settings");
            }
        }
    }

    #[Test]
    public function reading_an_invalid_saved_value_does_not_rewrite_the_row(): void
    {
        $this->save(['scan_interval_minutes' => 0, 'allowed_locations' => 'not json']);
        $before = (array) DB::table(self::TABLE)->first();

        $s = NodeSettings::current();

        $this->assertSame(25, $s->scanIntervalMinutes, 'premise: the invalid value was ignored');
        $this->assertSame($before, (array) DB::table(self::TABLE)->first());
    }

    // --- nothing saved: the configuration, read exactly as before ---

    #[Test]
    public function with_no_row_every_value_is_the_configuration(): void
    {
        $this->assertSame(0, DB::table(self::TABLE)->count(), 'premise: nothing saved');

        $s = NodeSettings::current();

        $this->assertSame(self::NODE_A, $s->nodeId);
        $this->assertAllConfigured($s);
    }

    #[Test]
    public function with_an_all_null_row_every_value_is_the_configuration(): void
    {
        $this->save([]);

        $this->assertAllConfigured(NodeSettings::current());
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function configuredPulling(): array
    {
        return [
            'false'   => [false, false],
            '"false"' => ['false', false],
            '"FALSE"' => ['FALSE', false],
            'int 0'   => [0, false],
            '"0"'     => ['0', false],
            '"off"'   => ['off', false],
            '"Off"'   => ['Off', false],
            '"no"'    => ['no', false],
            '"NO"'    => ['NO', false],
            'true'    => [true, true],
            '"true"'  => ['true', true],
            'int 1'   => [1, true],
            '"on"'    => ['on', true],
            '"yes"'   => ['yes', true],
            'null'    => [null, true],
            '"maybe"' => ['maybe', true],
        ];
    }

    #[Test]
    #[DataProvider('configuredPulling')]
    public function configured_pulling_is_off_only_for_a_false_like_value(mixed $configured, bool $expected): void
    {
        config(['project-portfolio.pull_enabled' => $configured]);

        $s = NodeSettings::current();

        $this->assertSame($expected, $s->pullEnabled);
        $this->assertSame(SettingSource::Configuration, $s->pullEnabledSource);
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    public static function configuredPullInterval(): array
    {
        return [
            '30 is used as 60' => [30, 60],
            '"30"'             => ['30', 60],
            'int 0'            => [0, 60],
            'not an integer'   => ['abc', 60],
            '"7.5"'            => ['7.5', 60],
            'int 60'           => [60, 60],
            '"120"'            => ['120', 120],
            'int 600'          => [600, 600],
        ];
    }

    #[Test]
    #[DataProvider('configuredPullInterval')]
    public function the_configured_pull_interval_is_read_as_before(mixed $configured, int $expected): void
    {
        config(['project-portfolio.pull_interval_minutes' => $configured]);

        $s = NodeSettings::current();

        $this->assertSame($expected, $s->pullIntervalMinutes);
        $this->assertSame(SettingSource::Configuration, $s->pullIntervalSource);
    }

    #[Test]
    public function the_configured_scan_interval_is_read_as_an_integer(): void
    {
        config(['project-portfolio.scan_interval_minutes' => '7']);
        $this->assertSame(7, NodeSettings::current()->scanIntervalMinutes);

        config(['project-portfolio.scan_interval_minutes' => 40]);
        $this->assertSame(40, NodeSettings::current()->scanIntervalMinutes);
        $this->assertSame(SettingSource::Configuration, NodeSettings::current()->scanIntervalSource);
    }

    #[Test]
    public function the_configured_request_limits_are_whole_numbers_of_at_least_zero(): void
    {
        config([
            'project-portfolio.describe_per_run_limit' => '-3',
            'project-portfolio.describe_daily_limit'   => '15',
        ]);

        $s = NodeSettings::current();

        $this->assertSame(0, $s->requestsPerRun);
        $this->assertSame(15, $s->requestsPerDay);
        $this->assertSame(SettingSource::Configuration, $s->requestsPerRunSource);
        $this->assertSame(SettingSource::Configuration, $s->requestsPerDaySource);
    }

    #[Test]
    public function the_configured_locations_are_split_trimmed_and_relative_ones_dropped(): void
    {
        config(['project-portfolio.allowed_roots' => " /srv/a/ : relative ::/srv//b:/srv/a\n:\t/srv/c\t"]);

        $s = NodeSettings::current();

        $this->assertSame(['/srv/a', '/srv/b', '/srv/c'], $s->allowedLocations);
        $this->assertSame(SettingSource::Configuration, $s->allowedLocationsSource);
    }

    #[Test]
    public function a_configured_entry_ending_in_a_newline_or_tab_still_allows_paths_beneath_it(): void
    {
        $this->base = sys_get_temp_dir().'/project-portfolio-tests/'.bin2hex(random_bytes(8));
        mkdir($this->base.'/dir/inner', 0755, true);

        config(['project-portfolio.allowed_roots' => $this->base."/dir\n"]);
        $this->assertSame([$this->base.'/dir'], NodeSettings::current()->allowedLocations);
        $this->assertTrue(AllowedRoots::contains($this->base.'/dir/inner'));

        config(['project-portfolio.allowed_roots' => "\t".$this->base."/dir\t"]);
        $this->assertSame([$this->base.'/dir'], NodeSettings::current()->allowedLocations);
        $this->assertTrue(AllowedRoots::contains($this->base.'/dir/inner'));
    }

    #[Test]
    public function a_configured_entry_the_screen_could_not_save_is_still_in_effect(): void
    {
        config(['project-portfolio.allowed_roots' => "/srv/a:/srv/b\x01c"]);

        $s = NodeSettings::current();

        $this->assertSame(['/srv/a', "/srv/b\x01c"], $s->allowedLocations);
        $this->assertSame(SettingSource::Configuration, $s->allowedLocationsSource);
    }

    #[Test]
    public function with_no_configuration_the_built_in_defaults_apply(): void
    {
        $config = config('project-portfolio');
        foreach (array_keys(self::CONFIGURED) as $key) {
            unset($config[$key]);
        }
        config(['project-portfolio' => $config]);
        $this->assertFalse(config()->has('project-portfolio.allowed_roots'), 'premise: no configuration');

        $s = NodeSettings::current();

        $this->assertSame([], $s->allowedLocations);
        $this->assertTrue($s->pullEnabled);
        $this->assertSame(60, $s->pullIntervalMinutes);
        $this->assertSame(15, $s->scanIntervalMinutes);
        $this->assertSame(20, $s->requestsPerRun);
        $this->assertSame(200, $s->requestsPerDay);
        foreach (['allowedLocationsSource', 'pullEnabledSource', 'pullIntervalSource', 'scanIntervalSource', 'requestsPerRunSource', 'requestsPerDaySource'] as $source) {
            $this->assertSame(SettingSource::Configuration, $s->{$source}, $source);
        }
    }

    #[Test]
    public function configured_ignores_the_saved_row(): void
    {
        $this->save(self::allSaved());

        $this->assertAllConfigured(NodeSettings::configured());
    }

    // --- node id ---

    #[Test]
    public function with_no_node_id_nothing_is_read_and_every_value_is_the_configuration(): void
    {
        $this->save(self::allSaved());
        $this->asNode('');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $s = NodeSettings::current();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNull($s->nodeId);
        $this->assertAllConfigured($s);
        $this->assertSame([], array_values(array_filter(
            $queries,
            fn (array $q) => str_contains($q['query'], self::TABLE)
        )), 'no settings query without a node id');
    }

    #[Test]
    public function only_this_nodes_row_is_read(): void
    {
        $this->save(self::allSaved(), self::NODE_B);

        $this->assertAllConfigured(NodeSettings::current());

        $this->asNode(self::NODE_B);
        $s = NodeSettings::current();
        $this->assertSame(self::NODE_B, $s->nodeId);
        $this->assertSame(SettingSource::Settings, $s->scanIntervalSource);
        $this->assertSame(30, $s->scanIntervalMinutes);
    }

    #[Test]
    public function current_reads_one_row_by_primary_key(): void
    {
        $this->save(self::allSaved());

        DB::flushQueryLog();
        DB::enableQueryLog();
        NodeSettings::current();
        $queries = array_values(array_filter(
            DB::getQueryLog(),
            fn (array $q) => str_contains($q['query'], self::TABLE)
        ));
        DB::disableQueryLog();

        $this->assertCount(1, $queries, 'one settings read');
        $this->assertStringStartsWith('select', strtolower($queries[0]['query']));
        $this->assertContains(self::NODE_A, $queries[0]['bindings']);
    }

    // --- freshness ---

    #[Test]
    public function nothing_is_cached_between_two_reads(): void
    {
        $this->save(['scan_interval_minutes' => 30]);
        $this->assertSame(30, NodeSettings::current()->scanIntervalMinutes);

        DB::table(self::TABLE)->where('node_id', self::NODE_A)->update(['scan_interval_minutes' => 45]);

        $this->assertSame(45, NodeSettings::current()->scanIntervalMinutes, 'the second read sees the change');
    }

    #[Test]
    public function a_saved_row_appearing_later_is_seen_at_the_next_read(): void
    {
        $this->assertSame(25, NodeSettings::current()->scanIntervalMinutes);

        $this->save(['scan_interval_minutes' => 30]);

        $this->assertSame(30, NodeSettings::current()->scanIntervalMinutes);
    }

    #[Test]
    public function for_request_keeps_one_snapshot_per_request(): void
    {
        $this->save(['scan_interval_minutes' => 30]);
        $first = Request::create('/first');

        $this->assertSame(30, NodeSettings::forRequest($first)->scanIntervalMinutes);

        DB::table(self::TABLE)->where('node_id', self::NODE_A)->update(['scan_interval_minutes' => 45]);

        $this->assertSame(30, NodeSettings::forRequest($first)->scanIntervalMinutes, 'the same request keeps its snapshot');
        $this->assertSame(
            NodeSettings::forRequest($first),
            NodeSettings::forRequest($first),
            'the same snapshot object for the same request'
        );
        $this->assertSame(45, NodeSettings::forRequest(Request::create('/second'))->scanIntervalMinutes, 'a new request reads again');
        $this->assertSame(45, NodeSettings::current()->scanIntervalMinutes, 'current() is not affected by a request snapshot');
    }

    #[Test]
    public function for_request_reads_once_for_many_calls(): void
    {
        $this->save(['scan_interval_minutes' => 30]);
        $request = Request::create('/list');

        DB::flushQueryLog();
        DB::enableQueryLog();
        for ($i = 0; $i < 5; $i++) {
            NodeSettings::forRequest($request);
        }
        $queries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], self::TABLE));
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
    }

    // --- the model ---

    #[Test]
    public function the_node_setting_model_is_not_bridged(): void
    {
        $this->assertNotContains(
            EloquentMultiChainBridge::class,
            class_uses_recursive(NodeSetting::class),
            'NodeSetting is per node and never published'
        );
        $this->assertSame(self::TABLE, (new NodeSetting())->getTable());
        $this->assertSame('node_id', (new NodeSetting())->getKeyName());
    }
}
