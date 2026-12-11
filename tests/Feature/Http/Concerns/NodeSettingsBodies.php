<?php

namespace Tests\Feature\Http\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The node settings body and refusals from the API contract, fixed and
 * asserted verbatim, plus the calls and table snapshots the node settings
 * tests share.
 */
trait NodeSettingsBodies
{
    /** The top-level keys of the node settings body, exactly. */
    public const BODY_KEYS = [
        'node_configured', 'setup_sentence', 'changed_at', 'allowed_locations',
        'pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes',
        'requests_per_run', 'requests_per_day',
    ];

    public const LOCATIONS_KEYS = ['source', 'max', 'locations'];

    public const LOCATION_KEYS = ['key', 'path', 'status', 'whole_disk'];

    public const FLAG_KEYS = ['value', 'source'];

    public const NUMBER_KEYS = ['value', 'source', 'min', 'max'];

    /** The five settings saved with PUT, each with its refusal reason. */
    public const SCALAR_REFUSALS = [
        'pull_enabled'          => 'pull_enabled_invalid',
        'pull_interval_minutes' => 'pull_interval_invalid',
        'scan_interval_minutes' => 'scan_interval_invalid',
        'requests_per_run'      => 'requests_per_run_invalid',
        'requests_per_day'      => 'requests_per_day_invalid',
    ];

    /** The four number settings: [min, max] (API bounds). */
    public const NUMBER_BOUNDS = [
        'pull_interval_minutes' => [60, 525600],
        'scan_interval_minutes' => [1, 525600],
        'requests_per_run'      => [0, 1000000],
        'requests_per_day'      => [0, 1000000],
    ];

    /** The six settings DELETE resets. */
    public const RESETTABLE = [
        'pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes',
        'requests_per_run', 'requests_per_day', 'allowed_locations',
    ];

    /** reason → the fixed sentence (API "Refusals"). */
    public const NODE_SETTING_REFUSALS = [
        'node_not_configured'            => 'This node has no node id yet, so its portfolio settings cannot be changed here. The node owner must finish the node\'s setup.',
        'pull_enabled_invalid'           => 'Choose whether pulling is on or off.',
        'pull_interval_invalid'          => 'The pull interval must be a whole number of minutes from 60 to 525,600.',
        'scan_interval_invalid'          => 'The scan interval must be a whole number of minutes from 1 to 525,600.',
        'requests_per_run_invalid'       => 'Model requests per run must be a whole number from 0 to 1,000,000.',
        'requests_per_day_invalid'       => 'Model requests per day must be a whole number from 0 to 1,000,000.',
        'location_invalid'               => 'Enter the full path of a directory, starting with a slash, with no single-dot or double-dot parts and no control characters, at most 4,096 bytes.',
        'location_listed'                => 'That location is already in the list.',
        'too_many_locations'             => 'At most 100 allowed locations can be saved on this node.',
        'confirm_whole_disk'             => 'This location is the root directory, so it allows the whole disk. Confirm to save it.',
        'configured_locations_unsavable' => 'A location in the node\'s configuration cannot be saved here. The node owner must correct the node\'s configuration first.',
        'location_not_listed'            => 'That location is no longer in the list.',
    ];

    /** The new add/move sentences (API "Changed sentences"). */
    public const NEW_NO_ALLOWED_LOCATIONS = 'No allowed location on this node exists yet. Add one under Allowed locations on the Portfolio settings screen before adding projects.';

    public const NEW_OUTSIDE_ALLOWED = 'That path lies outside the locations this node allows. They are listed under Allowed locations on the Portfolio settings screen.';

    protected function showNodeSettings(User $user): TestResponse
    {
        return $this->actingAs($user)->getJson($this->api('/settings/node'));
    }

    /** @param array<string, mixed> $body */
    protected function addLocation(User $user, array $body): TestResponse
    {
        return $this->actingAs($user)->postJson($this->api('/settings/node/allowed-locations'), $body);
    }

    /**
     * POST a raw JSON body (for a value json_encode cannot carry, such as
     * invalid UTF-8).
     */
    protected function addLocationRaw(User $user, string $json): TestResponse
    {
        return $this->actingAs($user)->call(
            'POST',
            $this->api('/settings/node/allowed-locations'),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $json,
        );
    }

    /** PUT settings/node/{setting} with `{ "value": $value }`, unchecked. */
    protected function saveSetting(User $user, string $setting, mixed $value): TestResponse
    {
        return $this->actingAs($user)->putJson($this->api('/settings/node/'.$setting), ['value' => $value]);
    }

    /**
     * PUT settings/node/{setting} with a raw JSON body (for a value whose
     * JSON form matters, such as `5.0` or `1e3`), unchecked.
     */
    protected function saveSettingRaw(User $user, string $setting, string $json): TestResponse
    {
        return $this->actingAs($user)->call(
            'PUT',
            $this->api('/settings/node/'.$setting),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $json,
        );
    }

    /** DELETE settings/node/{setting}, unchecked. */
    protected function resetSetting(User $user, string $setting): TestResponse
    {
        return $this->actingAs($user)->deleteJson($this->api('/settings/node/'.$setting));
    }

    /** GET settings/node/allowed-locations/{key}/removal, unchecked. */
    protected function locationRemoval(User $user, string $key): TestResponse
    {
        return $this->actingAs($user)->getJson($this->api('/settings/node/allowed-locations/'.$key.'/removal'));
    }

    /** DELETE settings/node/allowed-locations/{key}, unchecked. */
    protected function removeLocation(User $user, string $key): TestResponse
    {
        return $this->actingAs($user)->deleteJson($this->api('/settings/node/allowed-locations/'.$key));
    }

    /** The key the API gives an entry: the lowercase hex sha256 of the entry as shown. */
    protected static function keyOf(string $entry): string
    {
        return hash('sha256', $entry);
    }

    /** Every row of the settings table, every column, as stored. */
    protected function settingsTable(): array
    {
        return DB::table('project_portfolio_node_settings')->orderBy('node_id')->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /** The saved allowed locations of $nodeId, decoded (null when not saved). */
    protected function savedLocations(string $nodeId = self::NODE_A): ?array
    {
        $raw = DB::table('project_portfolio_node_settings')->where('node_id', $nodeId)->value('allowed_locations');

        return $raw === null ? null : json_decode((string) $raw, true, 8, JSON_THROW_ON_ERROR);
    }

    /**
     * Assert a 422 node settings refusal: exactly `{reason, message}` with
     * the fixed sentence, ≤ 255 characters, echoing none of $submitted.
     *
     * @param list<string> $submitted values the request carried
     */
    protected function assertNodeSettingRefusal(TestResponse $response, string $reason, array $submitted = []): void
    {
        $response->assertStatus(422);
        $this->assertSame(
            ['reason' => $reason, 'message' => self::NODE_SETTING_REFUSALS[$reason]],
            $response->json(),
            "the {$reason} refusal body",
        );

        $message = self::NODE_SETTING_REFUSALS[$reason];
        $this->assertLessThanOrEqual(255, mb_strlen($message), "the {$reason} sentence is ≤ 255 characters");
        foreach ($submitted as $value) {
            $trimmed = trim($value);
            if ($trimmed !== '' && $trimmed !== '/') {
                $this->assertFalse(str_contains($message, $trimmed), "the {$reason} sentence must not echo the submitted value");
            }
        }
    }

    /** The shown entry of the body whose path is $path, or null. */
    protected function shownLocation(array $body, string $path): ?array
    {
        foreach ($body['allowed_locations']['locations'] as $location) {
            if ($location['path'] === $path) {
                return $location;
            }
        }

        return null;
    }

    /** @return list<string> the shown paths, in order */
    protected function shownPaths(array $body): array
    {
        return array_column($body['allowed_locations']['locations'], 'path');
    }
}
