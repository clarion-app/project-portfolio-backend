<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The settings belong to a node, so on a node with no node id they are
 * shown from configuration with the setup sentence, and every change is
 * refused with one fixed sentence that names no id. Nothing is written.
 */
class NodeSettingsNoNodeTest extends TestCase
{
    use NodeSettingsBodies;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function without_a_node_id_the_configuration_is_shown_with_the_setup_sentence(): void
    {
        $code = $this->fixtures->plainDir('code');
        config([
            'project-portfolio.allowed_roots'         => $code,
            'project-portfolio.scan_interval_minutes' => 25,
        ]);
        $this->asNode('');

        $body = $this->showNodeSettings($this->makeUser())->assertStatus(200)->json();

        $this->assertSame(self::BODY_KEYS, array_keys($body));
        $this->assertFalse($body['node_configured']);
        $this->assertSame(self::NODE_SETTING_REFUSALS['node_not_configured'], $body['setup_sentence']);
        $this->assertNull($body['changed_at']);
        $this->assertSame('configuration', $body['allowed_locations']['source']);
        $this->assertSame([$code], $this->shownPaths($body));
        $this->assertSame(['value' => 25, 'source' => 'configuration', 'min' => 1, 'max' => 525600], $body['scan_interval_minutes']);
        foreach (['pull_enabled', 'pull_interval_minutes', 'requests_per_run', 'requests_per_day'] as $name) {
            $this->assertSame('configuration', $body[$name]['source'], $name);
        }
        $this->assertSame([], $this->settingsTable(), 'reading writes nothing');
    }

    #[Test]
    public function without_a_node_id_a_location_cannot_be_added(): void
    {
        $code = $this->fixtures->plainDir('code');
        $this->asNode('');

        $response = $this->addLocation($this->makeUser(), ['path' => $code]);

        $this->assertNodeSettingRefusal($response, 'node_not_configured', [$code]);
        $this->assertSame([], $this->settingsTable(), 'nothing written');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    public function without_a_node_id_the_refusal_comes_before_an_invalid_path(): void
    {
        $this->asNode('');

        $this->assertNodeSettingRefusal($this->addLocation($this->makeUser(), ['path' => 'relative']), 'node_not_configured');
        $this->assertSame([], $this->settingsTable());
    }

    /** @return array<string, array{0: string, 1: mixed}> setting, a value it takes */
    public static function validValues(): array
    {
        return [
            'pull_enabled'          => ['pull_enabled', false],
            'pull_interval_minutes' => ['pull_interval_minutes', 120],
            'scan_interval_minutes' => ['scan_interval_minutes', 40],
            'requests_per_run'      => ['requests_per_run', 7],
            'requests_per_day'      => ['requests_per_day', 70],
        ];
    }

    #[Test]
    #[DataProvider('validValues')]
    public function without_a_node_id_no_setting_can_be_saved(string $setting, mixed $value): void
    {
        $this->asNode('');

        $this->assertNodeSettingRefusal($this->saveSetting($this->makeUser(), $setting, $value), 'node_not_configured');
        $this->assertSame([], $this->settingsTable(), 'nothing written');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    #[DataProvider('validValues')]
    public function without_a_node_id_the_refusal_comes_before_an_invalid_value(string $setting): void
    {
        $this->asNode('');

        $this->assertNodeSettingRefusal($this->saveSetting($this->makeUser(), $setting, 'abc'), 'node_not_configured');
        $this->assertSame([], $this->settingsTable());
    }

    /** @return array<string, array{0: string}> */
    public static function resettable(): array
    {
        return array_combine(self::RESETTABLE, array_map(fn (string $s): array => [$s], self::RESETTABLE));
    }

    #[Test]
    #[DataProvider('resettable')]
    public function without_a_node_id_no_setting_can_be_reset(string $setting): void
    {
        $this->asNode('');

        $this->assertNodeSettingRefusal($this->resetSetting($this->makeUser(), $setting), 'node_not_configured');
        $this->assertSame([], $this->settingsTable(), 'nothing written');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    public function without_a_node_id_no_location_can_be_counted_or_removed(): void
    {
        $code = $this->fixtures->plainDir('code');
        config(['project-portfolio.allowed_roots' => $code]);
        $this->asNode('');
        $user = $this->makeUser();
        $shown = $this->showNodeSettings($user)->assertStatus(200)->json('allowed_locations.locations');
        $this->assertSame([$code], array_column($shown, 'path'), 'premise: the configured location is shown');

        foreach ([$shown[0]['key'], self::keyOf($code.'/never-listed')] as $key) {
            $this->assertNodeSettingRefusal($this->locationRemoval($user, $key), 'node_not_configured');
            $this->assertNodeSettingRefusal($this->removeLocation($user, $key), 'node_not_configured');
        }
        $this->assertSame([], $this->settingsTable(), 'nothing written');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    public function without_a_node_id_the_refusal_comes_before_an_unsavable_configured_list(): void
    {
        $code = $this->fixtures->plainDir('code');
        config(['project-portfolio.allowed_roots' => $code.":".$this->fixtures->root()."/a\x01b"]);
        $this->asNode('');
        $user = $this->makeUser();

        $this->assertNodeSettingRefusal($this->locationRemoval($user, self::keyOf($code)), 'node_not_configured');
        $this->assertNodeSettingRefusal($this->removeLocation($user, self::keyOf($code)), 'node_not_configured');
        $this->assertSame([], $this->settingsTable());
    }
}
