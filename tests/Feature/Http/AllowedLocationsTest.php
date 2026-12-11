<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Support\ProjectFixtures;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * POST settings/node/allowed-locations: adding an allowed location on this
 * node. The path is normalised (surrounding spaces, runs of slashes, a
 * trailing slash) and stored as typed, never resolved; a path that does not
 * exist yet, or is not a directory, is accepted and allows nothing until it
 * is a directory. The first add copies the configured list. Each refusal is
 * a fixed sentence echoing nothing and leaves the settings table exactly as
 * it was.
 */
class AllowedLocationsTest extends TestCase
{
    use NodeSettingsBodies;
    use SavesNodeSettings;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    // --- accepted ---

    #[Test]
    public function adding_an_existing_directory_saves_it_and_answers_the_full_body(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $code = $this->fixtures->plainDir('code');
        $user = $this->makeUser();

        $response = $this->addLocation($user, ['path' => $code])->assertStatus(200);

        $body = $response->json();
        $this->assertSame(self::BODY_KEYS, array_keys($body), 'the full settings body');
        $this->assertSame('settings', $body['allowed_locations']['source']);
        $this->assertSame([$code], $this->shownPaths($body));
        $this->assertSame(
            ['key' => hash('sha256', $code), 'path' => $code, 'status' => 'directory', 'whole_disk' => false],
            $this->shownLocation($body, $code),
        );
        $this->assertTrue(Carbon::parse($body['changed_at'])->equalTo(Carbon::now()), 'changed_at is the time of the add');
        $this->assertSame([$code], $this->savedLocations());
        $this->assertSame($body, $this->showNodeSettings($user)->assertStatus(200)->json(), 'GET shows what the add answered');
    }

    #[Test]
    public function an_add_changes_only_the_list_and_the_time_of_the_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $this->saveNodeSettings(['scan_interval_minutes' => 33, 'requests_per_run' => 4]);
        $before = $this->nodeSettingsRow();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
        $code = $this->fixtures->plainDir('code');

        $this->addLocation($this->makeUser(), ['path' => $code])->assertStatus(200);

        $after = $this->nodeSettingsRow();
        foreach (['node_id', 'pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day', 'created_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], "{$column} is unchanged");
        }
        $this->assertSame([$code], $this->savedLocations());
        $this->assertNotSame($before['changed_at'], $after['changed_at'], 'changed_at moves');
    }

    #[Test]
    public function the_first_add_copies_the_configured_list_and_appends(): void
    {
        $a = $this->fixtures->root().'/a';
        $b = $this->fixtures->root().'/b';
        $c = $this->fixtures->root().'/c';
        config(['project-portfolio.allowed_roots' => "{$a}:{$b}"]);

        $body = $this->addLocation($this->makeUser(), ['path' => $c])->assertStatus(200)->json();

        $this->assertSame([$a, $b, $c], $this->savedLocations(), 'the configured entries then the new one');
        $this->assertSame([$a, $b, $c], $this->shownPaths($body));
        $this->assertSame('settings', $body['allowed_locations']['source']);
    }

    #[Test]
    public function the_first_add_saves_configured_entries_trimmed_as_they_were_read(): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $c = $this->fixtures->plainDir('c');
        config(['project-portfolio.allowed_roots' => "{$a}\n:\t{$b}\t"]);

        $this->addLocation($this->makeUser(), ['path' => $c])->assertStatus(200);

        $this->assertSame([$a, $b, $c], $this->savedLocations(), 'a trailing newline or tab in the configuration does not make the list unsavable');
    }

    #[Test]
    public function the_first_add_drops_relative_and_empty_configured_entries_and_normalises_the_rest(): void
    {
        $a = $this->fixtures->plainDir('a');
        $c = $this->fixtures->plainDir('c');
        config(['project-portfolio.allowed_roots' => "relative::{$a}/:{$a}//x:{$a}"]);

        $this->addLocation($this->makeUser(), ['path' => $c])->assertStatus(200);

        $this->assertSame([$a, "{$a}/x", $c], $this->savedLocations());
    }

    #[Test]
    public function a_saved_list_failing_its_read_rule_is_replaced_by_the_configured_list_plus_the_new_entry(): void
    {
        $a = $this->fixtures->root().'/a';
        $c = $this->fixtures->root().'/c';
        config(['project-portfolio.allowed_roots' => $a]);
        $this->saveNodeSettings(['allowed_locations' => '["relative/entry"]']);

        $this->addLocation($this->makeUser(), ['path' => $c])->assertStatus(200);

        $this->assertSame([$a, $c], $this->savedLocations(), 'the list the screen showed (the configured one) plus the new entry');
    }

    #[Test]
    public function a_second_add_appends_to_the_saved_list(): void
    {
        $one = $this->fixtures->plainDir('one');
        $two = $this->fixtures->plainDir('two');
        $user = $this->makeUser();

        $this->addLocation($user, ['path' => $one])->assertStatus(200);
        $this->addLocation($this->makeUser(), ['path' => $two])->assertStatus(200);

        $this->assertSame([$one, $two], $this->savedLocations(), 'any signed-in user adds to the node\'s one list');
    }

    /** @return array<string, array{0: string, 1: string}> typed → stored, relative to the run root */
    public static function normalisedInputs(): array
    {
        return [
            'surrounding spaces' => ['  {root}/code  ', '{root}/code'],
            'runs of slashes'    => ['{root}//code///sub', '{root}/code/sub'],
            'trailing slash'     => ['{root}/code/', '{root}/code'],
        ];
    }

    #[Test]
    #[DataProvider('normalisedInputs')]
    public function the_typed_path_is_stored_normalised(string $typed, string $stored): void
    {
        $root = $this->fixtures->root();
        $typed = str_replace('{root}', $root, $typed);
        $stored = str_replace('{root}', $root, $stored);

        $body = $this->addLocation($this->makeUser(), ['path' => $typed])->assertStatus(200)->json();

        $this->assertSame([$stored], $this->savedLocations());
        $this->assertSame([$stored], $this->shownPaths($body));
    }

    #[Test]
    public function a_path_that_does_not_exist_yet_is_accepted_and_allows_projects_once_created(): void
    {
        $later = $this->fixtures->root().'/later';
        $user = $this->makeUser();

        $body = $this->addLocation($user, ['path' => $later])->assertStatus(200)->json();

        $this->assertSame('not_found', $this->shownLocation($body, $later)['status']);
        $this->assertFalse(is_dir($later), 'nothing is created on disk');
        $this->assertFalse($this->projectList($user)['meta']['adding_enabled'], 'a location not found allows nothing yet');

        mkdir($later.'/project', 0700, true);

        $this->assertSame('directory', $this->shownLocation($this->showNodeSettings($user)->assertStatus(200)->json(), $later)['status']);
        $this->assertTrue($this->projectList($user)['meta']['adding_enabled']);
        $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $later.'/project'])->assertStatus(201);
    }

    #[Test]
    public function a_file_is_accepted_as_not_a_directory_and_allows_nothing(): void
    {
        $file = $this->fixtures->root().'/a-file';
        file_put_contents($file, 'x');
        $elsewhere = $this->fixtures->plainDir('elsewhere');
        $user = $this->makeUser();

        $body = $this->addLocation($user, ['path' => $file])->assertStatus(200)->json();

        $this->assertSame('not_directory', $this->shownLocation($body, $file)['status']);
        $this->assertSame([$file], $this->savedLocations());

        $list = $this->projectList($user);
        $this->assertFalse($list['meta']['adding_enabled'], 'a list holding only a file enables no adding');

        $refused = $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $elsewhere])->assertStatus(422);
        $this->assertSame('outside_allowed', $refused->json('reason'), 'adding is refused as before');
        $this->assertSame(0, DB::table('project_portfolio_projects')->count());
    }

    // --- refused ---

    /** @return array<string, array{0: mixed}> */
    public static function invalidPaths(): array
    {
        return [
            'null'                    => [null],
            'an integer'              => [5],
            'a boolean'               => [true],
            'an array'                => [['/srv/code']],
            'empty'                   => [''],
            'only spaces'             => ['   '],
            'relative'                => ['srv/code'],
            'relative dot'            => ['./srv'],
            'NUL'                     => ["/srv/co\0de"],
            'tab inside'              => ["/srv/co\tde"],
            'trailing tab'            => ["/srv/code\t"],
            'leading tab'             => ["\t/srv/code"],
            'newline inside'          => ["/srv/co\nde"],
            'trailing newline'        => ["/srv/code\n"],
            'carriage return'         => ["/srv/code\r"],
            'DEL'                     => ["/srv/co\x7Fde"],
            'C1 (U+0085)'             => ["/srv/co\u{0085}de"],
            'a . segment'             => ['/srv/./code'],
            'a trailing . segment'    => ['/srv/code/.'],
            'a .. segment'            => ['/srv/../code'],
            'a trailing .. segment'   => ['/srv/code/..'],
            '4,097 bytes'             => ['/'.str_repeat('a', 4096)],
            '4,097 bytes, multi-byte' => ['/'.str_repeat('é', 2048)],
        ];
    }

    #[Test]
    #[DataProvider('invalidPaths')]
    public function an_invalid_path_is_refused_and_nothing_changes(mixed $path): void
    {
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addMinute());

        $response = $this->addLocation($this->makeUser(), ['path' => $path]);

        $this->assertNodeSettingRefusal($response, 'location_invalid', is_string($path) ? [$path] : []);
        $this->assertSame($before, $this->settingsTable(), 'a refusal writes nothing');
    }

    #[Test]
    public function a_missing_path_is_refused(): void
    {
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();

        $this->assertNodeSettingRefusal($this->addLocation($this->makeUser(), []), 'location_invalid');
        $this->assertSame($before, $this->settingsTable());
    }

    #[Test]
    public function a_path_that_is_not_valid_utf8_is_refused(): void
    {
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();

        $response = $this->addLocationRaw($this->makeUser(), "{\"path\":\"/srv/\xFF\xFEcode\"}");

        $this->assertNodeSettingRefusal($response, 'location_invalid');
        $this->assertSame($before, $this->settingsTable());
    }

    /** @return array<string, array{0: string}> the listed entry is {root}/code */
    public static function listedForms(): array
    {
        return [
            'exactly'          => ['{root}/code'],
            'trailing slash'   => ['{root}/code/'],
            'leading space'    => [' {root}/code'],
            'doubled slashes'  => ['{root}//code'],
        ];
    }

    #[Test]
    #[DataProvider('listedForms')]
    public function a_path_already_listed_after_normalisation_is_refused(string $typed): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addMinute());

        $response = $this->addLocation($this->makeUser(), ['path' => str_replace('{root}', $this->fixtures->root(), $typed)]);

        $this->assertNodeSettingRefusal($response, 'location_listed', [$code]);
        $this->assertSame($before, $this->settingsTable());
    }

    #[Test]
    public function a_path_already_in_the_configured_list_is_refused_on_the_first_add(): void
    {
        $code = $this->fixtures->plainDir('code');
        config(['project-portfolio.allowed_roots' => $code.'/']);
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();

        $this->assertNodeSettingRefusal($this->addLocation($this->makeUser(), ['path' => $code]), 'location_listed', [$code]);
        $this->assertSame($before, $this->settingsTable(), 'the configured list is not copied by a refused add');
    }

    /** @return array<string, array{0: string}> a configured value the screen could not save ({root} replaced) */
    public static function unsavableConfigurations(): array
    {
        return [
            'a control character inside an entry' => ["{root}/a\x01b:{root}/ok"],
            'an entry over 4,096 bytes'           => ['{root}/'.str_repeat('a', 4096)],
            'invalid UTF-8 in an entry'           => ["{root}/\xFF\xFE"],
            'more than 100 entries'               => ['{many}'],
        ];
    }

    #[Test]
    #[DataProvider('unsavableConfigurations')]
    public function an_unsavable_configured_list_refuses_the_first_add(string $configured): void
    {
        $root = $this->fixtures->root();
        $many = implode(':', array_map(fn (int $i) => "{$root}/entry-{$i}", range(1, 101)));
        config(['project-portfolio.allowed_roots' => str_replace(['{root}', '{many}'], [$root, $many], $configured)]);
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();
        $new = $this->fixtures->plainDir('new');

        $response = $this->addLocation($this->makeUser(), ['path' => $new]);

        $this->assertNodeSettingRefusal($response, 'configured_locations_unsavable', [$new]);
        $this->assertSame($before, $this->settingsTable(), 'nothing is copied or added');
    }

    #[Test]
    public function an_invalid_path_is_refused_before_an_unsavable_configured_list(): void
    {
        config(['project-portfolio.allowed_roots' => $this->fixtures->root()."/a\x01b"]);

        $this->assertNodeSettingRefusal($this->addLocation($this->makeUser(), ['path' => 'relative']), 'location_invalid');
    }

    #[Test]
    public function an_unsavable_configured_list_is_refused_before_a_listed_path(): void
    {
        $code = $this->fixtures->plainDir('code');
        config(['project-portfolio.allowed_roots' => "{$code}:".$this->fixtures->root()."/a\x01b"]);

        $this->assertNodeSettingRefusal($this->addLocation($this->makeUser(), ['path' => $code]), 'configured_locations_unsavable');
    }

    /** @return array<string, mixed> the decoded GET projects body */
    private function projectList($user): array
    {
        return $this->actingAs($user)->getJson($this->api('/projects'))->assertStatus(200)->json();
    }
}
