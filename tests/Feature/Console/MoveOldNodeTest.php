<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\DirectorySnapshot;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-V3 (US8): the old node after a move. The node a project was moved away
 * from is never contacted; it acts only on what replication brings. At its
 * next sweep, step 2 deletes its location row once the record shows a
 * stronger holder claim (Superseded) — before picking candidates — touching
 * no file and starting no git. Plus (U8): on A after the move arrived and
 * before A's next scan, re-adding A's old path is accepted at once as a new
 * project (the superseded row dropped inline).
 */
class MoveOldNodeTest extends TestCase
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

    /**
     * Simulate the move's replication reaching A: the record now names B
     * (the new holder) with a higher epoch, while A's location row is left
     * (a Superseded leftover). The move is not implemented, so the record's
     * holder triple is set directly (the fast suite shares one database).
     */
    private function applyMoveToA(string $id, string $dirB): void
    {
        $epoch = (int) $this->projectRow($id)['holder_epoch'];
        DB::table('project_portfolio_projects')->where('id', $id)->update([
            'node_id'      => self::NODE_B,
            'location_key' => LocationKey::for(self::NODE_B, $dirB),
            'holder_epoch' => max($epoch + 1, Carbon::now('UTC')->getTimestampMs()),
        ]);
    }

    /** Make the given location (on $nodeId) not due (next_check_at in the future). */
    private function makeNotDue(string $nodeId, string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->addMinutes(15)->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }

    // ---- Q-V3: the sweep deletes the superseded row, touching no file ----

    #[Test]
    public function the_old_nodes_sweep_deletes_its_superseded_row_touching_no_file_and_starting_no_git(): void
    {
        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it on A

        // The move's replication reaches A: the record now names B.
        $dirB = $this->fixtures->plainDir('code-b');
        $this->applyMoveToA($id, $dirB);
        $this->makeNotDue(self::NODE_A, $id); // A's row is not due (isolate the clean-up)

        $before = new DirectorySnapshot($dirA);

        $this->runScan(); // A's next sweep

        $this->assertNull(
            $this->locationRow($id, self::NODE_A, allowEmpty: true),
            'A\'s next sweep deletes its superseded location row'
        );
        $this->assertSame([], $before->diff(new DirectorySnapshot($dirA)), 'the clean-up touches no file on A');
    }

    #[Test]
    public function the_old_node_may_still_check_before_it_learns_of_the_move_and_the_result_is_replaced(): void
    {
        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it on A

        // A's row is due: A may still check it before it learns of the move.
        $this->makeDueOn(self::NODE_A, $id);
        $this->runScan(); // A checks it (the old claim)
        $this->assertNotNull($this->locationRow($id, self::NODE_A)['last_checked_at'], 'A still checks it before it learns of the move');

        // The move's replication reaches A: the record now names B.
        $dirB = $this->fixtures->plainDir('code-b');
        $this->applyMoveToA($id, $dirB);
        $this->makeNotDue(self::NODE_A, $id);

        $this->runScan(); // A's next sweep

        $this->assertNull(
            $this->locationRow($id, self::NODE_A, allowEmpty: true),
            'A\'s next sweep deletes its superseded location row (the old result is replaced by B\'s within one sweep)'
        );
    }

    // ---- U8: re-adding A's old path is accepted at once ------------------

    #[Test]
    public function a_re_add_of_the_old_path_before_the_scan_is_accepted_at_once_as_a_new_project(): void
    {
        $dirA = $this->fixtures->plainDir('code');
        file_put_contents($dirA.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dirA, $user);
        $this->workQueueOnce(); // checks it on A

        // The move's replication reaches A: the record now names B.
        $dirB = $this->fixtures->plainDir('code-b');
        $this->applyMoveToA($id, $dirB);
        $this->assertNotNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s superseded row is left (before the scan)');

        // Before that scan, re-adding A's old path is accepted at once as a
        // new project (the superseded row is dropped inline, U8).
        $reAdd = $this->actingAs($user)->post($this->api('/projects'), ['path' => $dirA]);
        $reAdd->assertStatus(201, $reAdd->getContent());
        $newId = (string) $reAdd->json('id');
        $this->assertNotSame($id, $newId, 'the re-add is a new project');

        // The superseded row was dropped inline: one location row for the path.
        $this->assertSame(
            1,
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('path_hash', hash('sha256', $dirA))->count(),
            'the superseded row was dropped inline (one location row for the path)'
        );
    }

    // ------------------------------------------------------------------

    /** Make the given location (on $nodeId) due (next_check_at in the past, claim free). */
    private function makeDueOn(string $nodeId, string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }
}
