<?php

namespace Tests\Feature\Bridge;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * Q-V4 (US8): stale publishes, applied through the real datastream:new-block
 * (ReplicatesRows). On the new holder, an item from the old node with the
 * lower claim does not make it drop its row or refuse its check; its next
 * sweep reasserts with exactly one item carrying its node_id, location_key,
 * holder_epoch, then checks and replaces the facts; on the old node, applying
 * that item yields Superseded and its row is dropped — no ping-pong over
 * repeated sweeps (publish count bounded). Equal epochs: the smaller node id
 * wins on both sides. Three nodes (A holds; moves to B and to C from views
 * that had not seen each other, C's epoch higher): applying the two items in
 * both orders on A, B and C, C keeps its row, B drops its row at its next
 * sweep, and the record on all three names C. A record naming this node at
 * this key with a higher epoch raises the row's epoch at the next sweep
 * without a publish, and a GET before that sweep writes nothing (U9).
 */
class StalePublishTest extends TestCase
{
    use ScanChecks;

    /** The third node for the G2 three-node scenario. */
    private const NODE_C = '33333333-3333-4333-8333-333333333333';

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

    // ---- Q-V4 core: the new holder keeps its row, reasserts, the old node drops ----

    #[Test]
    public function a_stale_item_from_the_old_node_does_not_make_the_new_holder_drop_its_row(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it on A
        $epochA = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // Simulate the move to B: the record names B (higher epoch), B has a row.
        $dirB = $this->fixtures->plainDir('code-b');
        $epochB = $epochA + 1000;
        $this->setHolder($id, self::NODE_B, $dirB, $epochB);
        $this->createRow(self::NODE_B, $id, $dirB, $epochB, due: false);
        $this->assertNotNull($this->locationRow($id, self::NODE_A), 'A\'s row is left (a leftover)');

        // Apply A's stale item (its check, the lower claim) on B.
        $replicates = new ReplicatesRows($this, $bridge);
        $replicates->apply(1); // the check item (the add is item 0)

        // B does not drop its row (HoldsStale) and does not refuse its check.
        $this->assertNotNull($this->locationRow($id, self::NODE_B), 'B keeps its row (a stale item cannot make the new holder give up)');

        // B's next sweep reasserts (the record names B again) and checks.
        $this->makeDueOn(self::NODE_B, $id);
        $this->asNode(self::NODE_B);
        $this->runScan();
        $this->assertSame(self::NODE_B, $this->projectRow($id)['node_id'], 'B\'s sweep reasserts (the record names B again)');
        $this->assertNotNull($this->locationRow($id, self::NODE_B)['last_checked_at'], 'B\'s sweep checks and replaces the facts');

        // Apply B's item on A: A's row is Superseded and its sweep drops it.
        $bRaw = null;
        foreach (array_slice($bridge->published, 2) as $p) {
            if (($p['entry']['tableData']['node_id'] ?? null) === self::NODE_B) {
                $bRaw = $p['raw'];
            }
        }
        $this->assertNotNull($bRaw, 'B published an item carrying its claim');
        $replicates->applyRaw($bRaw);
        $this->asNode(self::NODE_A);
        $this->runScan();
        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s sweep drops its superseded row');
        $this->assertSame(self::NODE_B, $this->projectRow($id)['node_id'], 'the record names B (the effective holder)');

        // No ping-pong: repeated sweeps publish nothing new.
        $publishedBefore = count($bridge->published);
        $this->makeNotDue(self::NODE_B, $id);
        $this->asNode(self::NODE_B);
        $this->runScan();
        $this->asNode(self::NODE_A);
        $this->runScan();
        $this->assertSame($publishedBefore, count($bridge->published), 'no ping-pong over repeated sweeps (publish count bounded)');
    }

    // ---- Q-V4: equal epochs, the smaller node id wins on both sides ----

    #[Test]
    public function equal_epochs_the_smaller_node_id_wins_on_both_sides(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it on A
        $epoch = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // B also has a row at the same epoch (a competing claim, equal epochs);
        // the record names A (the smaller node id).
        $dirB = $this->fixtures->plainDir('code-b');
        $this->createRow(self::NODE_B, $id, $dirB, $epoch, due: false);
        $this->setHolder($id, self::NODE_A, $dirA, $epoch);

        // B's sweep: B's row is Superseded (A beats B by the smaller node id) → dropped.
        $this->asNode(self::NODE_B);
        $this->runScan();
        $this->assertNull($this->locationRow($id, self::NODE_B, allowEmpty: true), 'B\'s row is dropped (A beats B by the smaller node id)');

        // A's sweep: A's row is Holds → kept.
        $this->asNode(self::NODE_A);
        $this->runScan();
        $this->assertNotNull($this->locationRow($id, self::NODE_A), 'A keeps its row (the smaller node id wins)');
    }

    // ---- Q-V4 three nodes (G2): competing moves end on the higher epoch ----

    #[Test]
    public function three_nodes_competing_moves_end_on_the_higher_epoch_in_both_orders(): void
    {
        $this->threeNodesEndOnTheHigherEpoch('B-then-C');
        $this->threeNodesEndOnTheHigherEpoch('C-then-B');
    }

    private function threeNodesEndOnTheHigherEpoch(string $order): void
    {
        $bridge = $this->enableRecordingBridge();
        $dirA = $this->fixtures->plainDir('code-'.$order);
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $this->asNode(self::NODE_A); // the previous order's sweeps ended on another node
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it on A
        $epochA = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // Two competing moves from views that had not seen each other: B and C,
        // C's epoch higher. Each node holds a row.
        $dirB = $this->fixtures->plainDir('code-b-'.$order);
        $dirC = $this->fixtures->plainDir('code-c-'.$order);
        $epochB = $epochA + 1000;
        $epochC = $epochB + 1000;
        $this->createRow(self::NODE_B, $id, $dirB, $epochB, due: false);
        $this->createRow(self::NODE_C, $id, $dirC, $epochC, due: false);

        // Apply the two move items in the given order (the record ends in the
        // last-applied state, as the bridge applies whole rows).
        if ($order === 'B-then-C') {
            $this->setHolder($id, self::NODE_B, $dirB, $epochB);
            $this->setHolder($id, self::NODE_C, $dirC, $epochC);
        } else {
            $this->setHolder($id, self::NODE_C, $dirC, $epochC);
            $this->setHolder($id, self::NODE_B, $dirB, $epochB);
        }

        // Run each node's sweep until the claim converges on the higher
        // epoch (C), bounded (FR-043: every node must *end up* agreeing, not
        // that one round of sweeps suffices — in the C-then-B order the
        // record names B first, so B's row drops on its second sweep, after
        // C's reassert).
        $rounds = 0;
        do {
            foreach ([self::NODE_A, self::NODE_B, self::NODE_C] as $node) {
                $this->asNode($node);
                $this->runScan();
            }
            $rounds++;
            $cRow = $this->locationRow($id, self::NODE_C, allowEmpty: true);
            $bRow = $this->locationRow($id, self::NODE_B, allowEmpty: true);
            $recordNode = $this->projectRow($id)['node_id'];
        } while ($rounds < 3 && ($cRow === null || $bRow !== null || $recordNode !== self::NODE_C));

        $this->assertNotNull($this->locationRow($id, self::NODE_C), 'C keeps its row (the higher epoch wins)');
        $this->assertNull($this->locationRow($id, self::NODE_B, allowEmpty: true), 'B drops its row (the lower epoch loses)');
        $this->assertSame(self::NODE_C, $this->projectRow($id)['node_id'], 'the record names C on every node');
    }

    // ---- U9: the record's higher epoch raises the row's epoch at the next sweep ----

    #[Test]
    public function a_record_naming_this_node_with_a_higher_epoch_raises_the_rows_epoch_at_the_next_sweep_without_a_publish(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on A
        $rowEpoch = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // The record names A at A's key with a higher epoch (a per-node restore
        // from a newer backup, or a future item of A's own applied).
        DB::table('project_portfolio_projects')->where('id', $id)->update(['holder_epoch' => $rowEpoch + 1000]);
        $this->makeNotDue(self::NODE_A, $id); // isolate the raise from a check

        $publishedBefore = count($bridge->published);
        $this->asNode(self::NODE_A);
        $this->runScan();

        $this->assertSame($rowEpoch + 1000, (int) $this->locationRow($id, self::NODE_A)['holder_epoch'], 'the sweep raises the row\'s epoch to the record\'s');
        $this->assertSame($publishedBefore, count($bridge->published), 'the raise publishes nothing');
    }

    // ---- R17 / SCAN step 7: a check that finds the directory gone reasserts in its save ----

    #[Test]
    public function a_check_that_finds_the_directory_missing_while_holds_stale_publishes_this_nodes_claim(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on A
        $rowEpoch = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // An older item of this node's own, applied late: the record names A
        // at A's key with a lower epoch (HoldsStale).
        DB::table('project_portfolio_projects')->where('id', $id)->update(['holder_epoch' => $rowEpoch - 1000]);

        // The directory is gone; the check (driven through the job) marks it missing.
        unlink($dir.'/a.txt');
        rmdir($dir);
        $publishedBefore = count($bridge->published);
        $this->asNode(self::NODE_A);
        \ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob::dispatch($id);
        $this->workQueueOnce();

        $record = $this->projectRow($id);
        $this->assertTrue((bool) $record['missing'], 'the check marks the project missing');
        $this->assertSame($rowEpoch, (int) $record['holder_epoch'], 'the same save restores this node\'s claim (no stale claim is republished)');
        $published = array_slice($bridge->published, $publishedBefore);
        $this->assertNotEmpty($published, 'the missing mark is published');
        foreach ($published as $p) {
            $this->assertSame($rowEpoch, (int) $p['entry']['tableData']['holder_epoch'], 'every item carries this node\'s claim');
        }
    }

    #[Test]
    public function a_reassert_replaces_the_stale_facts_even_inside_this_nodes_publish_hour(): void
    {
        // FR-040: after a stale item from the old node, the holder's next
        // sweep reasserts and its check replaces the stale facts at once,
        // even though this node saved a coalescible change minutes ago.
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // the first check on A
        $rowEpoch = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // A coalescible change saved 10 minutes ago opened this node's hour.
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)
            ->update(['coalesced_publish_at' => Carbon::now('UTC')->subMinutes(10)->toDateTimeString()]);

        // A stale item applied: an older claim and the old node's facts.
        DB::table('project_portfolio_projects')->where('id', $id)->update([
            'holder_epoch' => $rowEpoch - 1000,
            'file_count'   => 999,
        ]);

        // Another coalescible change on disk, then the sweep.
        file_put_contents($dir.'/b.txt', 'b');
        $this->makeDueOn(self::NODE_A, $id);
        $this->asNode(self::NODE_A);
        $this->runScan();

        $record = $this->projectRow($id);
        $this->assertSame($rowEpoch, (int) $record['holder_epoch'], 'the sweep reasserts this node\'s claim');
        $this->assertSame(2, (int) $record['file_count'], 'the check replaces the stale facts at once, not after the hour');
    }

    #[Test]
    public function a_get_before_the_sweep_leaves_the_row_unchanged(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on A
        $rowEpoch = (int) $this->locationRow($id, self::NODE_A)['holder_epoch'];

        // The record names A at A's key with a higher epoch.
        DB::table('project_portfolio_projects')->where('id', $id)->update(['holder_epoch' => $rowEpoch + 1000]);

        $publishedBefore = count($bridge->published);
        $this->asNode(self::NODE_A);
        $this->actingAs($user)->get($this->api('/projects/'.$id))->assertStatus(200);

        $this->assertSame($rowEpoch, (int) $this->locationRow($id, self::NODE_A)['holder_epoch'], 'a GET leaves the row\'s epoch unchanged (the verdict is pure)');
        $this->assertSame($publishedBefore, count($bridge->published), 'a GET publishes nothing');
    }

    // ------------------------------------------------------------------

    /** Set the record's holder triple (node_id, location_key, holder_epoch) directly (the move is not implemented). */
    private function setHolder(string $id, string $nodeId, string $dir, int $epoch): void
    {
        DB::table('project_portfolio_projects')->where('id', $id)->update([
            'node_id'      => $nodeId,
            'location_key' => LocationKey::for($nodeId, $dir),
            'holder_epoch' => $epoch,
        ]);
    }

    /** Create (or replace) a node's location row for the project. */
    private function createRow(string $nodeId, string $id, string $dir, int $epoch, bool $due = true): void
    {
        DB::table('project_portfolio_locations')->updateOrInsert(
            ['node_id' => $nodeId, 'project_id' => $id],
            [
                'holder_epoch'          => $epoch,
                'path'                => $dir,
                'path_hash'           => hash('sha256', $dir),
                'next_check_at'       => ($due ? Carbon::now('UTC')->subMinute() : Carbon::now('UTC')->addMinutes(15))->toDateTimeString(),
                'check_requested_at'  => null,
                'last_checked_at'     => null,
                'last_success_at'     => null,
                'claim_token'         => null,
                'claimed_until'       => null,
                'fingerprint'         => null,
                'uncommitted_fingerprint' => null,
                'coalesced_publish_at' => null,
                'head_oid'            => null,
                'error_code'          => null,
                'error_message'       => null,
                'consecutive_failures' => 0,
                'created_at'          => Carbon::now('UTC')->toDateTimeString(),
                'updated_at'          => Carbon::now('UTC')->toDateTimeString(),
            ]
        );
    }

    /** Make the given location (on $nodeId) due (next_check_at in the past, claim free). */
    private function makeDueOn(string $nodeId, string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }

    /** Make the given location (on $nodeId) not due (next_check_at in the future). */
    private function makeNotDue(string $nodeId, string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->addMinutes(15)->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }
}
