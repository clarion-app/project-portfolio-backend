<?php

namespace Tests\Feature\Bridge;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\Project;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-B1 (first part, US6): the bridge boundary. With the recording bridge,
 * the published payloads contain `node_id`, `location_key`, `holder_epoch`
 * and the facts, and contain no path, `path_hash`, fingerprint, claim
 * token, check time or error text (checked against every value in the
 * location row); a check with no change publishes nothing; a removal
 * publishes the soft delete.
 */
class BridgeBoundaryTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function published_payloads_contain_the_bridged_fields_and_no_location_secrets(): void
    {
        $bridge = $this->enableRecordingBridge();

        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it

        $payload = $bridge->payloadsFor('project_portfolio_projects');
        $this->assertNotEmpty($payload, 'the add and the check publish payloads');
        $last = $payload[count($payload) - 1]; // the check's update (the facts)
        $data = $last['tableData']; // the model attributes

        // The bridged fields and the facts are present.
        $row = $this->projectRow($id);
        $this->assertSame(self::NODE_A, $data['node_id'], 'the payload contains node_id');
        $this->assertSame($row['location_key'], $data['location_key'], 'the payload contains location_key');
        $this->assertSame((int) $row['holder_epoch'], (int) $data['holder_epoch'], 'the payload contains holder_epoch');
        $this->assertSame($row['kind'], $data['kind'], 'the payload contains the facts (kind)');
        $this->assertSame($row['name'], $data['name'], 'the payload contains the facts (name)');

        // No location secret (checked against every value in the location row).
        $location = $this->locationRow($id);
        $this->assertNoLocationSecret($last, $location, $dir);
    }

    #[Test]
    public function a_check_with_no_change_publishes_nothing(): void
    {
        $bridge = $this->enableRecordingBridge();

        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the add's check (publishes)
        $bridge->reset();

        // A second check with no change: make it due and run the sweep.
        $this->makeDue($id);
        $this->runScan();

        $this->assertSame([], $bridge->payloadsFor('project_portfolio_projects'), 'a check with no change publishes nothing');
    }

    #[Test]
    public function removal_publishes_the_soft_delete(): void
    {
        $bridge = $this->enableRecordingBridge();

        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it
        $bridge->reset();

        // Remove the project (a soft delete).
        Project::withTrashed()->where('id', $id)->first()->delete();

        $payload = $bridge->payloadsFor('project_portfolio_projects');
        $this->assertNotEmpty($payload, 'the removal publishes a payload');
        $this->assertNotNull($payload[count($payload) - 1]['tableData']['deleted_at'], 'the removal publishes the soft delete (deleted_at set)');
    }

    // ------------------------------------------------------------------
    // Q-V4 (T093): a move publishes exactly one item (the holder triple
    // save); a refused move publishes nothing. (Red until the move lands,
    // T096; the move is a 501 stub for now.)

    #[Test]
    public function a_move_publishes_exactly_one_item(): void
    {
        $bridge = $this->enableRecordingBridge();

        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it
        $bridge->reset();

        // Move it to B (a different directory on the same node is a repoint;
        // here a new directory). The move's own save publishes exactly one
        // item (the holder triple); the subsequent check is a separate publish.
        $dirB = $this->fixtures->plainDir('code-b');
        $move = $this->actingAs($user)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB]);
        $move->assertStatus(202, $move->getContent());

        $payload = $bridge->payloadsFor('project_portfolio_projects');
        $this->assertCount(1, $payload, 'a move publishes exactly one item (the holder triple save)');
    }

    #[Test]
    public function a_refused_move_publishes_nothing(): void
    {
        $bridge = $this->enableRecordingBridge();

        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it
        $bridge->reset();

        // Move here to the same real path is refused (409 already_held_here).
        $move = $this->actingAs($user)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirA]);
        $move->assertStatus(409, $move->getContent());

        $this->assertSame([], $bridge->payloadsFor('project_portfolio_projects'), 'a refused move publishes nothing');
    }

    // ------------------------------------------------------------------

    /**
     * T110(j): the whole journey — add, check, change, pause, resume, move to
     * B, B's sweep, A's sweep, remove — through the real endpoints and the
     * scan command, with the recording bridge. No published item ever
     * carries a path, path hash or other per-node value seen on either
     * node; the move publishes one item and A's clean-up publishes none.
     */
    #[Test]
    public function a_full_journey_never_publishes_a_per_node_value(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dirA = $this->fixtures->gitRepo('journey-a');
        $dirB = $this->fixtures->plainDir('journey-b');
        file_put_contents($dirB.'/b.txt', 'b');
        $user = $this->makeUser();
        $seen = [];
        $remember = function (string $id, string $node) use (&$seen): void {
            $row = $this->locationRow($id, $node);
            $seen[] = $row;
        };

        $this->asNode(self::NODE_A);
        $id = $this->add($dirA, $user);
        $this->workQueueOnce();
        $remember($id, self::NODE_A);

        // A change on A, checked by the sweep.
        file_put_contents($dirA.'/new.txt', 'change');
        $this->makeDue($id);
        $this->runScan();
        $remember($id, self::NODE_A);

        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/resume'))->assertStatus(202);
        $this->workQueueOnce();
        $remember($id, self::NODE_A);

        // Move to B: exactly one item.
        $this->asNode(self::NODE_B);
        $before = count($bridge->published);
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->assertStatus(202);
        $this->assertSame(1, count($bridge->published) - $before, 'the move publishes exactly one item');
        $this->workQueueOnce(); // B's queued check
        $this->runScan();       // B's sweep
        $remember($id, self::NODE_B);
        $this->assertSame(self::NODE_B, $this->projectRow($id)['node_id'], 'the record names B');

        // A's sweep drops its superseded row and publishes nothing.
        $this->asNode(self::NODE_A);
        $before = count($bridge->published);
        $this->runScan();
        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A drops its row');
        $this->assertSame($before, count($bridge->published), 'A\'s clean-up publishes nothing');

        // Remove from B.
        $this->asNode(self::NODE_B);
        $this->actingAs($user)->delete($this->api('/projects/'.$id))->assertStatus(204);

        $this->assertNotEmpty($bridge->payloadsFor('project_portfolio_projects'), 'the journey published items');
        // Decoded and re-encoded without escaping "/", so a path would match.
        $text = implode("\n", array_map(
            fn (array $p) => json_encode($p['entry'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $bridge->published,
        ));
        foreach ([$dirA, $dirB] as $path) {
            $this->assertFalse(str_contains($text, $path), 'no item carries a project path');
        }
        foreach ($seen as $row) {
            foreach (['path_hash', 'fingerprint', 'uncommitted_fingerprint', 'head_oid', 'claim_token'] as $col) {
                if (($row[$col] ?? '') !== '') {
                    $this->assertFalse(str_contains($text, (string) $row[$col]), "no item carries a location's {$col}");
                }
            }
        }
    }

    /**
     * Assert none of the location row's values (the per-node data) appears
     * in the published payload. The bridged record must not leak the
     * per-node location data.
     */
    private function assertNoLocationSecret(array $payload, array $location, string $dir): void
    {
        // The location row's values that must not leak (the per-node data).
        // node_id, project_id and holder_epoch are bridged fields (present
        // in the payload by design); consecutive_failures is an integer.
        // last_checked_at and last_success_at are set to now(), the same
        // instant as the record's updated_at (saved in the same
        // transaction), so they would match the record's updated_at — a
        // false positive; next_check_at (now + interval) is checked.
        $secrets = [
            'path'                 => (string) $location['path'],
            'path_hash'            => (string) $location['path_hash'],
            'fingerprint'          => (string) ($location['fingerprint'] ?? ''),
            'uncommitted_fingerprint' => (string) ($location['uncommitted_fingerprint'] ?? ''),
            'claim_token'          => (string) ($location['claim_token'] ?? ''),
            'claimed_until'        => (string) ($location['claimed_until'] ?? ''),
            'next_check_at'        => (string) ($location['next_check_at'] ?? ''),
            'check_requested_at'   => (string) ($location['check_requested_at'] ?? ''),
            'coalesced_publish_at' => (string) ($location['coalesced_publish_at'] ?? ''),
            'head_oid'             => (string) ($location['head_oid'] ?? ''),
            'error_code'           => (string) ($location['error_code'] ?? ''),
            'error_message'        => (string) ($location['error_message'] ?? ''),
        ];

        $text = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // an escaped "/" would hide a path
        foreach ($secrets as $name => $value) {
            if ($value === '') {
                continue; // null / empty (nothing to leak)
            }
            $this->assertFalse(
                str_contains($text, $value),
                "the published payload must not contain the location row's {$name}"
            );
        }

        // The full path (the real directory) must not leak either.
        $this->assertFalse(str_contains($text, $dir), 'the published payload must not contain the path');
    }

    /** Make the given location (on node A) due (next_check_at in the past, claim free). */
    private function makeDue(string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }
}
