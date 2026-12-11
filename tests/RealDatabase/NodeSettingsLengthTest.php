<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Node settings at their limits on strict MariaDB, saved over HTTP and read
 * back over HTTP and from the row: the highest and lowest value of each
 * number setting, as a JSON integer and as a digit string, and pulling on
 * and off; and the longest allowed locations list, 100 entries of 4,096
 * bytes each holding multi-byte characters, quotes and backslashes.
 */
#[Group('real-db')]
class NodeSettingsLengthTest extends RealDatabaseTestCase
{
    private const API = '/api/clarion-app/project-portfolio';

    private const TABLE = 'project_portfolio_node_settings';

    /** @return array<string, array{0: string, 1: mixed, 2: bool|int}> setting, value sent, value kept */
    public static function limits(): array
    {
        return [
            'pull interval, highest'          => ['pull_interval_minutes', 525600, 525600],
            'pull interval, highest string'   => ['pull_interval_minutes', '525600', 525600],
            'pull interval, lowest'           => ['pull_interval_minutes', 60, 60],
            'scan interval, highest'          => ['scan_interval_minutes', 525600, 525600],
            'scan interval, lowest'           => ['scan_interval_minutes', 1, 1],
            'requests per run, highest'       => ['requests_per_run', 1000000, 1000000],
            'requests per run, lowest'        => ['requests_per_run', 0, 0],
            'requests per day, highest'       => ['requests_per_day', 1000000, 1000000],
            'requests per day, highest string' => ['requests_per_day', '1000000', 1000000],
            'requests per day, lowest'        => ['requests_per_day', 0, 0],
            'pulling off'                     => ['pull_enabled', false, false],
            'pulling on'                      => ['pull_enabled', true, true],
        ];
    }

    #[Test]
    #[DataProvider('limits')]
    public function a_value_at_its_limit_is_saved_and_read_back_equal(string $setting, mixed $sent, bool|int $kept): void
    {
        $this->assertReady();
        $user = $this->user();

        $saved = $this->actingAs($user)->putJson(self::API.'/settings/node/'.$setting, ['value' => $sent]);

        $this->assertSame(200, $saved->getStatusCode(), $saved->getContent());
        $this->assertSame($kept, $saved->json($setting.'.value'));
        $this->assertSame('settings', $saved->json($setting.'.source'));
        $shown = $this->actingAs($user)->getJson(self::API.'/settings/node')->assertStatus(200)->json($setting);
        $this->assertSame($kept, $shown['value'], 'read back equal over HTTP');
        $this->assertSame('settings', $shown['source']);

        $raw = DB::table(self::TABLE)->where('node_id', self::NODE_A)->value($setting);
        $this->assertNotNull($raw, 'stored');
        $this->assertSame($kept, is_bool($kept) ? (bool) (int) $raw : (int) $raw, 'stored equal');
    }

    #[Test]
    public function all_five_at_their_highest_at_once_are_kept(): void
    {
        $this->assertReady();
        $user = $this->user();
        $highest = [
            'pull_interval_minutes' => 525600,
            'scan_interval_minutes' => 525600,
            'requests_per_run'      => 1000000,
            'requests_per_day'      => 1000000,
            'pull_enabled'          => true,
        ];
        foreach ($highest as $setting => $value) {
            $response = $this->actingAs($user)->putJson(self::API.'/settings/node/'.$setting, ['value' => $value]);
            $this->assertSame(200, $response->getStatusCode(), $setting.': '.$response->getContent());
        }

        $body = $this->actingAs($user)->getJson(self::API.'/settings/node')->assertStatus(200)->json();
        foreach ($highest as $setting => $value) {
            $this->assertSame($value, $body[$setting]['value'], $setting);
            $this->assertSame('settings', $body[$setting]['source'], $setting);
        }
    }

    #[Test]
    public function a_hundred_locations_of_the_longest_length_are_saved_and_read_back_equal(): void
    {
        $this->assertReady();
        $user = $this->user();
        $paths = array_map(fn (int $i): string => self::longestPath($i), range(1, 100));
        foreach ($paths as $path) {
            $this->assertSame(4096, strlen($path), 'premise: 4,096 bytes');
            $this->assertTrue(mb_check_encoding($path, 'UTF-8'), 'premise: valid UTF-8');
        }

        foreach ($paths as $i => $path) {
            $response = $this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => $path]);
            $this->assertSame(200, $response->getStatusCode(), 'add #'.($i + 1).': '.substr((string) $response->getContent(), 0, 300));
        }

        $body = $this->actingAs($user)->getJson(self::API.'/settings/node')->assertStatus(200)->json('allowed_locations');
        $this->assertSame('settings', $body['source']);
        $this->assertSame($paths, array_column($body['locations'], 'path'), 'read back equal over HTTP, in order');
        $this->assertSame(array_map(fn (string $p): string => hash('sha256', $p), $paths), array_column($body['locations'], 'key'));
        $raw = (string) DB::table(self::TABLE)->where('node_id', self::NODE_A)->value('allowed_locations');
        $this->assertSame($paths, json_decode($raw, true, 8, JSON_THROW_ON_ERROR), 'stored equal');

        $refused = $this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => '/one-more']);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame('too_many_locations', $refused->json('reason'));

        $removed = $this->actingAs($user)->deleteJson(self::API.'/settings/node/allowed-locations/'.hash('sha256', $paths[49]));
        $this->assertSame(200, $removed->getStatusCode(), substr((string) $removed->getContent(), 0, 300));
        $kept = array_values(array_diff_key($paths, [49 => true]));
        $this->assertSame($kept, array_column($removed->json('allowed_locations.locations'), 'path'), 'the one removed, the rest equal');
        $raw = (string) DB::table(self::TABLE)->where('node_id', self::NODE_A)->value('allowed_locations');
        $this->assertSame($kept, json_decode($raw, true, 8, JSON_THROW_ON_ERROR));
    }

    /** A 4,096-byte absolute path, unique by $i, with multi-byte characters, quotes and backslashes. */
    private static function longestPath(int $i): string
    {
        $path = sprintf('/locations-%03d/', $i).'naïve "quoted" \'single\' back\\slash\\\\ ünïcødé — 日本語 ';
        while (strlen($path) + 2 <= 4096) {
            $path .= 'é';
        }
        while (strlen($path) < 4096) {
            $path .= 'a';
        }

        return $path;
    }

    private function user(): User
    {
        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Settings User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }
}
