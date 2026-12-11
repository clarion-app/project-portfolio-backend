<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Feature\Scan\Concerns\ScanChecks;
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
 *
 * DELETE settings/node/allowed-locations/{key}: removing an allowed
 * location by the key the settings body shows for it. The first removal
 * from a configuration-sourced list saves the configured list minus the
 * entry; removing the last entry leaves a saved empty list, and only a
 * reset returns to the configuration. A removal changes no project or
 * location row: those projects keep their records and are refused at
 * their next check.
 */
class AllowedLocationsTest extends TestCase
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

    // --- the whole disk, the cap, nested and linked locations ---

    /** @return array<string, array{0: string}> a path that is, or resolves to, the root directory ({link} = a link to /) */
    public static function wholeDiskPaths(): array
    {
        return [
            'the root directory'      => ['/'],
            'the root, slash doubled' => ['//'],
            'a link to the root'      => ['{link}'],
        ];
    }

    #[Test]
    #[DataProvider('wholeDiskPaths')]
    public function the_whole_disk_is_refused_until_confirmed_then_saved(string $typed): void
    {
        $path = $this->wholeDiskPath($typed);
        $stored = $typed === '{link}' ? $path : '/';
        $user = $this->makeUser();
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addMinute());

        foreach ([[], ['confirm_whole_disk' => false], ['confirm_whole_disk' => 'true'], ['confirm_whole_disk' => 1]] as $unconfirmed) {
            $response = $this->addLocation($user, ['path' => $path] + $unconfirmed);
            $this->assertNodeSettingRefusal($response, 'confirm_whole_disk');
            $this->assertSame($before, $this->settingsTable(), 'nothing is saved before the whole disk is confirmed: '.json_encode($unconfirmed));
        }

        $body = $this->addLocation($user, ['path' => $path, 'confirm_whole_disk' => true])->assertStatus(200)->json();

        $this->assertSame([$stored], $this->savedLocations(), 'saved once confirmed');
        $this->assertSame(
            ['key' => self::keyOf($stored), 'path' => $stored, 'status' => 'directory', 'whole_disk' => true],
            $this->shownLocation($body, $stored),
        );
    }

    #[Test]
    public function the_hundredth_location_is_accepted_and_the_hundred_and_first_refused(): void
    {
        $root = $this->fixtures->root();
        $this->saveAllowedLocations(...array_map(fn (int $i): string => "{$root}/entry-{$i}", range(1, 99)));

        $this->addLocation($this->makeUser(), ['path' => "{$root}/entry-100"])->assertStatus(200);
        $this->assertCount(100, $this->savedLocations(), 'the hundredth is saved');
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addMinute());

        $refused = $this->addLocation($this->makeUser(), ['path' => "{$root}/entry-101"]);

        $this->assertNodeSettingRefusal($refused, 'too_many_locations');
        $this->assertSame($before, $this->settingsTable(), 'the hundred and first is not saved');
    }

    #[Test]
    public function the_cap_is_refused_before_the_whole_disk_question(): void
    {
        $root = $this->fixtures->root();
        $this->saveAllowedLocations(...array_map(fn (int $i): string => "{$root}/entry-{$i}", range(1, 100)));

        $this->assertNodeSettingRefusal($this->addLocation($this->makeUser(), ['path' => '/']), 'too_many_locations');
    }

    #[Test]
    public function a_path_beneath_a_listed_location_may_be_added(): void
    {
        $code = $this->fixtures->plainDir('code');
        $team = $this->fixtures->plainDir('code/team');
        $this->saveAllowedLocations($code);

        $body = $this->addLocation($this->makeUser(), ['path' => $team])->assertStatus(200)->json();

        $this->assertSame([$code, $team], $this->savedLocations());
        $this->assertSame([$code, $team], $this->shownPaths($body));
    }

    #[Test]
    public function a_location_written_through_a_link_allows_the_projects_beneath_its_target(): void
    {
        $real = $this->fixtures->plainDir('real');
        $project = $this->fixtures->plainDir('real/alpha');
        $link = $this->fixtures->symlink($this->fixtures->root(), 'linked', $real);
        $outside = $this->fixtures->plainDir('outside');
        $user = $this->makeUser();

        $body = $this->addLocation($user, ['path' => $link])->assertStatus(200)->json();
        $this->assertSame([$link], $this->savedLocations(), 'the link is stored as typed, not resolved');
        $this->assertSame('directory', $this->shownLocation($body, $link)['status']);

        $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $project])->assertStatus(201);
        $refused = $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $outside])->assertStatus(422);
        $this->assertSame('outside_allowed', $refused->json('reason'));
    }

    // --- remove ---

    #[Test]
    public function removing_a_location_saves_the_list_without_it_and_answers_the_full_body(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $c = $this->fixtures->plainDir('c');
        $this->saveNodeSettings(['allowed_locations' => [$a, $b, $c], 'scan_interval_minutes' => 33]);
        $before = $this->nodeSettingsRow();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
        $user = $this->makeUser();

        $body = $this->removeLocation($user, self::keyOf($b))->assertStatus(200)->json();

        $this->assertSame(self::BODY_KEYS, array_keys($body), 'the full settings body');
        $this->assertSame('settings', $body['allowed_locations']['source']);
        $this->assertSame([$a, $c], $this->shownPaths($body));
        $this->assertSame([$a, $c], $this->savedLocations());
        $this->assertTrue(Carbon::parse($body['changed_at'])->equalTo(Carbon::now()), 'changed_at is the time of the removal');
        $after = $this->nodeSettingsRow();
        foreach (['node_id', 'pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day', 'created_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], "{$column} is unchanged");
        }
        $this->assertSame($body, $this->showNodeSettings($user)->assertStatus(200)->json(), 'GET shows what the removal answered');
    }

    #[Test]
    public function the_first_removal_from_the_configured_list_saves_the_configured_list_without_it(): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $c = $this->fixtures->plainDir('c');
        config(['project-portfolio.allowed_roots' => "{$a}:{$b}:{$c}"]);

        $body = $this->removeLocation($this->makeUser(), self::keyOf($b))->assertStatus(200)->json();

        $this->assertSame([$a, $c], $this->savedLocations(), 'the configured entries without the removed one');
        $this->assertSame('settings', $body['allowed_locations']['source']);
        $this->assertSame([$a, $c], $this->shownPaths($body));
    }

    #[Test]
    public function every_shown_configured_entry_is_removed_by_its_shown_key(): void
    {
        $a = $this->fixtures->plainDir('a');
        $ab = $this->fixtures->plainDir('a/b');
        config(['project-portfolio.allowed_roots' => "{$a}/:{$a}//b:{$a}"]);
        $user = $this->makeUser();

        $shown = $this->showNodeSettings($user)->assertStatus(200)->json('allowed_locations.locations');
        $this->assertSame([$a, $ab], array_column($shown, 'path'), 'premise: shown once each, normalised');

        foreach ($shown as $entry) {
            $this->resetSetting($user, 'allowed_locations')->assertStatus(200);
            $this->assertNull($this->savedLocations(), 'premise: nothing saved');

            $response = $this->removeLocation($user, $entry['key']);

            $response->assertStatus(200);
            $expected = array_values(array_diff([$a, $ab], [$entry['path']]));
            $this->assertSame($expected, $this->savedLocations(), "the key shown for {$entry['path']} removes it");
            $this->assertSame($expected, $this->shownPaths($response->json()));
        }
    }

    /** @return array<string, array{0: string}> a saved allowed_locations value failing its read rule */
    public static function unreadableSavedLists(): array
    {
        return [
            'malformed JSON'   => ['["/srv/code"'],
            'a relative entry' => ['["relative/entry"]'],
        ];
    }

    #[Test]
    #[DataProvider('unreadableSavedLists')]
    public function an_add_to_an_unreadable_saved_list_starts_from_the_configured_list(string $saved): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $c = $this->fixtures->plainDir('c');
        config(['project-portfolio.allowed_roots' => "{$a}:{$b}"]);
        $this->saveNodeSettings(['allowed_locations' => $saved]);

        $this->addLocation($this->makeUser(), ['path' => $c])->assertStatus(200);

        $this->assertSame([$a, $b, $c], $this->savedLocations());
    }

    #[Test]
    #[DataProvider('unreadableSavedLists')]
    public function a_removal_from_an_unreadable_saved_list_starts_from_the_configured_list(string $saved): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        config(['project-portfolio.allowed_roots' => "{$a}:{$b}"]);
        $this->saveNodeSettings(['allowed_locations' => $saved]);
        $user = $this->makeUser();
        $shown = $this->showNodeSettings($user)->assertStatus(200)->json();
        $this->assertSame([$a, $b], $this->shownPaths($shown), 'premise: the configured list is shown');

        $body = $this->removeLocation($user, $this->shownLocation($shown, $a)['key'])->assertStatus(200)->json();

        $this->assertSame([$b], $this->savedLocations(), 'the configured list without the removed entry');
        $this->assertSame([$b], $this->shownPaths($body));
    }

    #[Test]
    public function removing_the_last_location_leaves_a_saved_empty_list_until_reset(): void
    {
        $code = $this->fixtures->plainDir('code');
        $configured = $this->fixtures->plainDir('configured');
        $project = $this->fixtures->plainDir('code/alpha');
        config(['project-portfolio.allowed_roots' => $configured]);
        $user = $this->makeUser();
        $this->addLocation($user, ['path' => $code])->assertStatus(200);
        $this->removeLocation($user, self::keyOf($configured))->assertStatus(200);
        $this->assertSame([$code], $this->savedLocations(), 'premise: only the screen\'s location is left');

        $body = $this->removeLocation($user, self::keyOf($code))->assertStatus(200)->json();

        $this->assertSame([], $this->savedLocations(), 'a saved empty list, not "not saved"');
        $this->assertSame(['source' => 'settings', 'max' => 100, 'locations' => []], $body['allowed_locations']);
        $this->assertFalse($this->projectList($user)['meta']['adding_enabled'], 'nothing is allowed');
        $refused = $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $project])->assertStatus(422);
        $this->assertSame('no_allowed_locations', $refused->json('reason'), 'the configured location does not come back by itself');

        $reset = $this->resetSetting($user, 'allowed_locations')->assertStatus(200)->json();

        $this->assertNull($this->savedLocations(), 'only a reset returns to the configuration');
        $this->assertSame('configuration', $reset['allowed_locations']['source']);
        $this->assertSame([$configured], $this->shownPaths($reset));
    }

    #[Test]
    public function removing_the_only_configured_location_leaves_a_saved_empty_list(): void
    {
        $code = $this->fixtures->plainDir('code');
        config(['project-portfolio.allowed_roots' => $code]);

        $body = $this->removeLocation($this->makeUser(), self::keyOf($code))->assertStatus(200)->json();

        $this->assertSame([], $this->savedLocations());
        $this->assertSame('settings', $body['allowed_locations']['source']);
        $this->assertSame([], $body['allowed_locations']['locations']);
    }

    #[Test]
    public function a_key_that_is_not_listed_is_refused_and_nothing_changes(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addMinute());
        $user = $this->makeUser();

        foreach ([self::keyOf($code.'/elsewhere'), self::keyOf($code.'/'), str_repeat('0', 64)] as $key) {
            $this->assertNodeSettingRefusal($this->removeLocation($user, $key), 'location_not_listed');
            $this->assertNodeSettingRefusal($this->locationRemoval($user, $key), 'location_not_listed');
            $this->assertSame($before, $this->settingsTable(), 'a refusal writes nothing');
        }
    }

    #[Test]
    public function a_key_removed_already_is_refused(): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $this->saveAllowedLocations($a, $b);
        $user = $this->makeUser();
        $this->removeLocation($user, self::keyOf($a))->assertStatus(200);

        $this->assertNodeSettingRefusal($this->removeLocation($this->makeUser(), self::keyOf($a)), 'location_not_listed');
        $this->assertSame([$b], $this->savedLocations());
    }

    #[Test]
    #[DataProvider('unsavableConfigurations')]
    public function an_unsavable_configured_list_refuses_the_first_removal(string $configured): void
    {
        $root = $this->fixtures->root();
        $many = implode(':', array_map(fn (int $i) => "{$root}/entry-{$i}", range(1, 101)));
        $value = str_replace(['{root}', '{many}'], [$root, $many], $configured);
        config(['project-portfolio.allowed_roots' => $value]);
        $this->saveNodeSettings(['scan_interval_minutes' => 20]);
        $before = $this->settingsTable();
        $user = $this->makeUser();
        // The key of the first configured entry, as the settings body shows it.
        $listed = self::keyOf(trim(explode(':', $value)[0]));

        foreach ([$listed, self::keyOf($root.'/never-listed')] as $key) {
            $this->assertNodeSettingRefusal($this->removeLocation($user, $key), 'configured_locations_unsavable');
            $this->assertNodeSettingRefusal($this->locationRemoval($user, $key), 'configured_locations_unsavable');
        }
        $this->assertSame($before, $this->settingsTable(), 'nothing is copied or removed');
    }

    /** @return array<string, array{0: string}> a key the route does not take */
    public static function malformedKeys(): array
    {
        return [
            'short'             => [str_repeat('a', 63)],
            'long'              => [str_repeat('a', 65)],
            'upper-case hex'    => [strtoupper(hash('sha256', '/srv/code'))],
            'not hex'           => [str_repeat('g', 64)],
            'a word'            => ['code'],
            'an encoded path'   => ['%2Fsrv%2Fcode'],
        ];
    }

    #[Test]
    #[DataProvider('malformedKeys')]
    public function a_key_of_another_shape_is_not_found_and_nothing_runs(string $key): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $before = $this->settingsTable();
        Carbon::setTestNow(Carbon::now()->addMinute());
        $user = $this->makeUser();

        foreach (['DELETE' => $this->removeLocation($user, $key), 'removal' => $this->locationRemoval($user, $key)] as $label => $response) {
            $this->assertSame(404, $response->status(), "{$label}: ".$response->getContent());
            $this->assertNotContains($response->json('reason'), array_keys(self::NODE_SETTING_REFUSALS), "{$label}: no node settings answer");
        }
        $this->assertSame($before, $this->settingsTable(), 'nothing written');
        $this->assertSame([$code], $this->savedLocations());
    }

    #[Test]
    public function without_sign_in_no_location_is_counted_or_removed(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->saveAllowedLocations($code);
        $before = $this->settingsTable();
        $key = self::keyOf($code);
        $bad = ['Authorization' => 'Bearer not-a-real-token'];

        $requests = [
            'removal, no token'       => fn () => $this->getJson($this->api('/settings/node/allowed-locations/'.$key.'/removal')),
            'removal, invalid token'  => fn () => $this->withHeaders($bad)->getJson($this->api('/settings/node/allowed-locations/'.$key.'/removal')),
            'DELETE, no token'        => fn () => $this->deleteJson($this->api('/settings/node/allowed-locations/'.$key)),
            'DELETE, invalid token'   => fn () => $this->withHeaders($bad)->deleteJson($this->api('/settings/node/allowed-locations/'.$key)),
        ];
        foreach ($requests as $label => $send) {
            $response = $send();
            $this->assertSame(401, $response->status(), $label.': '.$response->getContent());
            $this->assertNull($response->json('affected_projects'), $label.': nothing counted');
            $this->assertSame($before, $this->settingsTable(), $label.': nothing written');
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    public function any_signed_in_user_adds_and_removes_locations_another_user_added(): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $first = $this->makeUser();
        $second = $this->makeUser();
        $this->addLocation($first, ['path' => $a])->assertStatus(200);
        $this->addLocation($first, ['path' => $b])->assertStatus(200);

        $this->locationRemoval($second, self::keyOf($a))->assertStatus(200);
        $this->removeLocation($second, self::keyOf($a))->assertStatus(200);
        $c = $this->fixtures->plainDir('c');
        $this->addLocation($second, ['path' => $c])->assertStatus(200);
        $this->removeLocation($first, self::keyOf($c))->assertStatus(200);

        $this->assertSame([$b], $this->savedLocations(), 'the node\'s one list, changed by either user');
    }

    #[Test]
    public function a_removal_publishes_nothing(): void
    {
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $this->saveAllowedLocations($a, $b);
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $this->locationRemoval($user, self::keyOf($a))->assertStatus(200);
        $this->removeLocation($user, self::keyOf($a))->assertStatus(200);

        $this->assertSame([$b], $this->savedLocations(), 'premise: the removal happened');
        $this->assertSame([], $bridge->published, 'node settings are never shared with other nodes');
    }

    #[Test]
    public function a_removal_changes_no_project_and_its_projects_are_refused_at_their_next_check(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        config(['project-portfolio.scan_interval_minutes' => 15]);
        $code = $this->fixtures->plainDir('code');
        $kept = $this->fixtures->plainDir('kept');
        $alpha = $this->fixtures->plainDir('code/alpha');
        $beta = $this->fixtures->plainDir('code/beta');
        $gamma = $this->fixtures->plainDir('kept/gamma');
        $owner = $this->makeUser();
        $this->addLocation($owner, ['path' => $code])->assertStatus(200);
        $this->addLocation($owner, ['path' => $kept])->assertStatus(200);
        $alphaId = $this->addAndCheck($alpha, $owner);
        $betaId = $this->addAndCheck($beta, $this->makeUser());
        $gammaId = $this->addAndCheck($gamma, $owner);
        $this->assertNoFailedJobs();
        foreach ([$alphaId, $betaId, $gammaId] as $id) {
            $this->assertNull($this->locationRow($id)['error_code'], 'premise: checked clean');
        }
        $projects = $this->tableRows('project_portfolio_projects');
        $locations = $this->tableRows('project_portfolio_locations');
        Carbon::setTestNow(Carbon::now()->addMinute());

        $this->assertSame(2, $this->locationRemoval($owner, self::keyOf($code))->assertStatus(200)->json('affected_projects'));
        $this->removeLocation($owner, self::keyOf($code))->assertStatus(200);

        $this->assertSame([$kept], $this->savedLocations(), 'premise: the location is removed');
        $this->assertSame($projects, $this->tableRows('project_portfolio_projects'), 'no project row changes');
        $this->assertSame($locations, $this->tableRows('project_portfolio_locations'), 'no location row changes');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued by the removal');

        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->assertSame(0, $this->runScan());

        foreach ([$alphaId, $betaId] as $id) {
            $this->assertSame('outside_allowed', $this->locationRow($id)['error_code'], 'refused at its next check');
            $this->assertNull($this->projectRow($id)['deleted_at'], 'the project keeps its record');
        }
        $this->assertNull($this->locationRow($gammaId)['error_code'], 'a project under the remaining location is checked clean');
        $this->assertSame(3, DB::table('project_portfolio_projects')->whereNull('deleted_at')->count());
    }

    /** $typed with {link} replaced by a link to the root directory made under the run root. */
    private function wholeDiskPath(string $typed): string
    {
        if ($typed !== '{link}') {
            return $typed;
        }

        return $this->fixtures->symlink($this->fixtures->root(), 'disk', '/');
    }

    /** @return list<array<string, mixed>> every row of $table, every column, in a fixed order */
    private function tableRows(string $table): array
    {
        $order = $table === 'project_portfolio_projects' ? ['id'] : ['node_id', 'project_id'];
        $query = DB::table($table);
        foreach ($order as $column) {
            $query->orderBy($column);
        }

        return $query->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return array<string, mixed> the decoded GET projects body */
    private function projectList($user): array
    {
        return $this->actingAs($user)->getJson($this->api('/projects'))->assertStatus(200)->json();
    }
}
