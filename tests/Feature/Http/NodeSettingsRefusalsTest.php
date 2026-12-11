<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\NodeSettingsBodies;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * PUT settings/node/{setting} refuses every value that is not exactly what
 * the setting takes: a JSON boolean for pulling, and for the four numbers a
 * JSON integer or a string of ASCII digits only, within the setting's
 * bounds. Each refusal answers `422 { reason, message }` with the setting's
 * fixed sentence, echoes nothing and changes nothing. A setting name the
 * API does not know (or `allowed_locations`, which is changed only by add
 * and remove) never reaches a controller: the router refuses it.
 */
class NodeSettingsRefusalsTest extends TestCase
{
    use NodeSettingsBodies;
    use SavesNodeSettings;

    /** For each number setting: a value inside its bounds, written in the refused shapes. */
    private const IN_RANGE = [
        'pull_interval_minutes' => 90,
        'scan_interval_minutes' => 5,
        'requests_per_run'      => 5,
        'requests_per_day'      => 5,
    ];

    /** Out-of-bounds values per number setting (as raw JSON). */
    private const OUT_OF_BOUNDS = [
        'pull_interval_minutes' => ['59', '525601', '0', '-1', '"59"', '"525601"', '5'],
        'scan_interval_minutes' => ['0', '525601', '-1', '"0"', '"525601"'],
        'requests_per_run'      => ['-1', '1000001', '"1000001"'],
        'requests_per_day'      => ['-1', '1000001', '"1000001"'],
    ];

    /**
     * @return array<string, array{0: string, 1: string}> setting, the raw
     *                                                    JSON body sent
     */
    public static function refusedValues(): array
    {
        $cases = [];
        foreach (self::IN_RANGE as $setting => $n) {
            $shapes = [
                'a float'                  => "{$n}.0",
                'a float string'           => "\"{$n}.0\"",
                'a signed string'          => "\"+{$n}\"",
                'a negative string'        => "\"-{$n}\"",
                'an exponent'              => '1e3',
                'an exponent string'       => '"1e3"',
                'a hex string'             => '"0x10"',
                'a leading space'          => "\" {$n}\"",
                'a trailing tab'           => "\"{$n}\\t\"",
                'non-ASCII digits'         => '"٣"',
                'an over-long digit string' => '"99999999999999999999"',
                'an empty string'          => '""',
                'null'                     => 'null',
                'letters'                  => '"abc"',
                'true'                     => 'true',
                'false'                    => 'false',
                'a list'                   => "[{$n}]",
                'an object'                => "{\"n\": {$n}}",
            ];
            foreach ($shapes as $label => $raw) {
                $cases["{$setting}: {$label}"] = [$setting, '{"value": '.$raw.'}'];
            }
            foreach (self::OUT_OF_BOUNDS[$setting] as $raw) {
                $cases["{$setting}: out of bounds {$raw}"] = [$setting, '{"value": '.$raw.'}'];
            }
            $cases["{$setting}: no value"] = [$setting, '{}'];
            $cases["{$setting}: not an object"] = [$setting, (string) $n];
        }

        foreach ([
            'the string "true"' => '"true"',
            'the string "1"'    => '"1"',
            'the number 1'      => '1',
            'the number 0'      => '0',
            'null'              => 'null',
            'the string "on"'   => '"on"',
            'an empty string'   => '""',
            'a list'            => '[true]',
        ] as $label => $raw) {
            $cases["pull_enabled: {$label}"] = ['pull_enabled', '{"value": '.$raw.'}'];
        }
        $cases['pull_enabled: no value'] = ['pull_enabled', '{}'];

        return $cases;
    }

    #[Test]
    #[DataProvider('refusedValues')]
    public function a_value_the_setting_does_not_take_is_refused_with_its_sentence(string $setting, string $json): void
    {
        // The row exists beforehand (another setting saved), so "nothing
        // changed" covers every column of it.
        $this->saveNodeSettings([
            'requests_per_day'      => 9,
            'scan_interval_minutes' => 30,
        ]);
        $before = $this->settingsTable();

        $response = $this->saveSettingRaw($this->makeUser(), $setting, $json);

        // The whole body is compared with the fixed sentence, so nothing
        // submitted can be echoed (short numbers also occur in the bounds
        // the sentence names, so they are not searched for).
        $this->assertNodeSettingRefusal($response, self::SCALAR_REFUSALS[$setting]);
        $this->assertSame($before, $this->settingsTable(), 'a refusal changes nothing');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
    }

    #[Test]
    #[DataProvider('refusedValues')]
    public function a_refused_value_leaves_the_setting_in_effect_as_it_was(string $setting, string $json): void
    {
        $user = $this->makeUser();
        $shown = $this->showNodeSettings($user)->assertStatus(200)->json($setting);

        $this->saveSettingRaw($user, $setting, $json)->assertStatus(422);

        $this->assertSame($shown, $this->showNodeSettings($user)->assertStatus(200)->json($setting));
        $this->assertSame('configuration', $shown['source'], 'premise: nothing saved');
    }

    /**
     * The router refuses these before any controller: 404 for a name no
     * route takes, 405 where the same path has a route for another method
     * only (`allowed_locations` is reset with DELETE; `allowed-locations`
     * takes POST to add, and a location is removed by its key).
     *
     * @return array<string, array{0: string, 1: string, 2: int}> method, setting, status
     */
    public static function unknownSettings(): array
    {
        return [
            'PUT allowed_locations'   => ['PUT', 'allowed_locations', 405],
            'PUT allowed-locations'   => ['PUT', 'allowed-locations', 405],
            'DELETE allowed-locations' => ['DELETE', 'allowed-locations', 405],
            'PUT an unknown name'     => ['PUT', 'colour', 404],
            'PUT another case'        => ['PUT', 'PULL_ENABLED', 404],
            'PUT the node id'         => ['PUT', 'node_id', 404],
            'PUT changed_at'          => ['PUT', 'changed_at', 404],
            'DELETE an unknown name'  => ['DELETE', 'colour', 404],
            'DELETE the node id'      => ['DELETE', 'node_id', 404],
            'DELETE changed_at'       => ['DELETE', 'changed_at', 404],
            'DELETE another case'     => ['DELETE', 'Scan_Interval_Minutes', 404],
        ];
    }

    #[Test]
    #[DataProvider('unknownSettings')]
    public function a_setting_the_api_does_not_know_is_refused_by_the_router_and_nothing_runs(string $method, string $setting, int $status): void
    {
        $this->saveNodeSettings(['requests_per_day' => 9]);
        $before = $this->settingsTable();

        $response = $this->actingAs($this->makeUser())->json($method, $this->api('/settings/node/'.$setting), ['value' => 5]);

        $this->assertSame($status, $response->status(), 'the router answers: '.$response->getContent());
        $this->assertNotContains($response->json('reason'), array_keys(self::NODE_SETTING_REFUSALS), 'no node settings refusal was answered');
        $this->assertSame($before, $this->settingsTable(), 'nothing written');
    }
}
