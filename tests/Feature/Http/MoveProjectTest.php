<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-V1 (US8): a move here. The project keeps its identity, name and stored
 * facts; the target node checks it straight away and from then on is the only
 * node that checks it; the old node's leftover row is left for its sweep.
 * Paused and missing are cleared (scenario 7); the kind may change (scenario
 * 8, the other kind's columns nulled); a move back to the node it came from
 * is the same project and replaces that node's leftover row instead of
 * refusing already_added (scenario 6, FR-042); a repoint on the holding node
 * (scenario 10, U2) keeps the id and name, repoints the location, and a check
 * in flight on the old row is discarded at the fence.
 */
class MoveProjectTest extends TestCase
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

    /** Add a checked project on $nodeId. Returns [id, user]. */
    private function addCheckedOn(string $nodeId, string $dir): array
    {
        $user = $this->makeUser();
        $this->asNode($nodeId);
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on $nodeId

        return [$id, $user];
    }

    /** POST /projects/{id}/move as $user on the current node. */
    private function move(string $id, string $path, ?\ClarionApp\Backend\Models\User $user = null)
    {
        $user ??= $this->makeUser();

        return $this->actingAs($user)->post($this->api('/projects/'.$id.'/move'), ['path' => $path]);
    }

    // ---- scenario 1: move to another node --------------------------------

    #[Test]
    public function a_move_to_another_node_keeps_the_identity_and_checks_there(): void
    {
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $this->fixtures->gitRepo('alpha'));
        $oldEpoch = (int) $this->projectRow($id)['holder_epoch'];

        $dirB = $this->fixtures->gitRepo('alpha-b');
        $this->asNode(self::NODE_B);
        $move = $this->move($id, $dirB, $user);
        $move->assertStatus(202, $move->getContent());

        $record = $this->projectRow($id);
        $this->assertSame(self::NODE_B, $record['node_id'], 'the record is held by B');
        $this->assertSame(LocationKey::for(self::NODE_B, $dirB), $record['location_key'], 'the location_key is B\'s');
        $this->assertGreaterThan($oldEpoch, (int) $record['holder_epoch'], 'the holder_epoch is higher');

        $this->assertNotNull($this->locationRow($id, self::NODE_B), 'a location row on B');
        $this->assertNotNull($this->locationRow($id, self::NODE_B)['check_requested_at'], 'the move makes it due now on B');
        $this->assertNotNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s leftover row is left (A\'s sweep drops it)');

        $this->workQueueOnce(); // the move's check runs on B
        $this->assertNotNull($this->locationRow($id, self::NODE_B)['last_checked_at'], 'checked straight away on B');
    }

    // ---- scenario 7: paused and missing are cleared ----------------------

    #[Test]
    public function a_move_clears_a_paused_mark_and_checks_straight_away(): void
    {
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $this->fixtures->plainDir('code'));

        $this->asNode(self::NODE_A);
        $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'))->assertStatus(200);
        $this->assertTrue((bool) $this->projectRow($id)['paused'], 'the project is paused before the move');

        $dirB = $this->fixtures->plainDir('code-b');
        $this->asNode(self::NODE_B);
        $this->move($id, $dirB, $user)->assertStatus(202);

        $this->assertFalse((bool) $this->projectRow($id)['paused'], 'the paused mark is cleared by the move');
        $this->workQueueOnce();
        $this->assertNotNull($this->locationRow($id, self::NODE_B)['last_checked_at'], 'checked on B straight away');
    }

    #[Test]
    public function a_move_clears_a_missing_mark_and_checks_straight_away(): void
    {
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $this->fixtures->plainDir('code'));

        // Rename the directory away and check: the project is missing.
        $dirA = $this->locationRow($id, self::NODE_A)['path'];
        rename($dirA, $dirA.'-away');
        $this->makeDueOn(self::NODE_A, $id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'the project is missing before the move');

        $dirB = $this->fixtures->plainDir('code-b');
        $this->asNode(self::NODE_B);
        $this->move($id, $dirB, $user)->assertStatus(202);

        $this->assertFalse((bool) $this->projectRow($id)['missing'], 'the missing mark is cleared by the move');
        $this->workQueueOnce();
        $this->assertNotNull($this->locationRow($id, self::NODE_B)['last_checked_at'], 'checked on B straight away');
    }

    // ---- scenario 8: the kind may change --------------------------------

    #[Test]
    public function a_git_moved_to_a_plain_directory_shows_the_plain_kind_and_nulls_the_git_columns(): void
    {
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $this->fixtures->gitRepo('alpha'));
        $this->assertSame('git', $this->projectRow($id)['kind'], 'the project is a git repository on A');
        $this->assertNotNull($this->projectRow($id)['git_branch'], 'the git columns are set on A');

        $dirB = $this->fixtures->plainDir('alpha-plain');
        file_put_contents($dirB.'/a.txt', 'a');
        $this->asNode(self::NODE_B);
        $this->move($id, $dirB, $user)->assertStatus(202);
        $this->workQueueOnce(); // the first check on B

        $record = $this->projectRow($id);
        $this->assertSame('plain', $record['kind'], 'the first check on B shows the plain kind');
        $this->assertNull($record['git_branch'], 'the other kind\'s columns are nulled (git_branch)');
        $this->assertNull($record['git_uncommitted'], 'the other kind\'s columns are nulled (git_uncommitted)');
        $this->assertNotNull($record['plain_newest_mtime'], 'the plain facts are set');
    }

    #[Test]
    public function a_plain_moved_to_a_git_repository_shows_the_git_kind_and_nulls_the_plain_columns(): void
    {
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $this->fixtures->plainDir('alpha'));
        $this->assertSame('plain', $this->projectRow($id)['kind'], 'the project is plain on A');

        $dirB = $this->fixtures->gitRepo('alpha-git');
        $this->asNode(self::NODE_B);
        $this->move($id, $dirB, $user)->assertStatus(202);
        $this->workQueueOnce(); // the first check on B

        $record = $this->projectRow($id);
        $this->assertSame('git', $record['kind'], 'the first check on B shows the git kind');
        $this->assertNull($record['plain_newest_mtime'], 'the other kind\'s columns are nulled (plain_newest_mtime)');
        $this->assertNotNull($record['git_branch'], 'the git facts are set');
    }

    // ---- scenario 6: move back to the node it came from (FR-042) --------

    #[Test]
    public function a_move_back_to_the_original_path_is_the_same_project_and_replaces_the_leftover_row(): void
    {
        $dirA = $this->fixtures->gitRepo('alpha');
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $dirA);
        $originalKey = LocationKey::for(self::NODE_A, $dirA);
        $this->assertSame($originalKey, $this->projectRow($id)['location_key'], 'the original location_key is A\'s');

        // Move to B, then back to A at the original path.
        $dirB = $this->fixtures->gitRepo('alpha-b');
        $this->asNode(self::NODE_B);
        $this->move($id, $dirB, $user)->assertStatus(202);
        $this->workQueueOnce(); // B's check

        $this->asNode(self::NODE_A);
        $moveBack = $this->move($id, $dirA, $user);
        $moveBack->assertStatus(202, $moveBack->getContent());

        $record = $this->projectRow($id);
        $this->assertSame(self::NODE_A, $record['node_id'], 'the record is held by A again');
        $this->assertSame($originalKey, $record['location_key'], 'the location_key is the original (A\'s)');

        // A's leftover row (from before the move) was replaced, not refused
        // already_added: one location row on A, at the original path.
        $this->assertSame(1, DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->count(), 'one location row on A (the leftover was replaced)');
        $this->assertNotNull($this->locationRow($id, self::NODE_A)['check_requested_at'], 'due now on A');

        $this->workQueueOnce(); // A's check
        $this->assertNotNull($this->locationRow($id, self::NODE_A)['last_checked_at'], 'checked on A straight away');
    }

    // ---- scenario 10: repoint on the holding node (U2) ------------------

    #[Test]
    public function a_repoint_on_the_holding_node_keeps_the_identity_and_repoints_the_location(): void
    {
        $dirA = $this->fixtures->plainDir('alpha');
        file_put_contents($dirA.'/a.txt', 'a');
        [$id, $user] = $this->addCheckedOn(self::NODE_A, $dirA);
        $oldEpoch = (int) $this->projectRow($id)['holder_epoch'];
        $name = $this->projectRow($id)['name'];

        // Rename the folder: the project goes missing.
        $dirA2 = $dirA.'-2';
        rename($dirA, $dirA2);
        $this->makeDueOn(self::NODE_A, $id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'the project is missing after the rename');

        // A check in flight on the old row (a claim token set before the move).
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)
            ->update(['claim_token' => \Illuminate\Support\Str::uuid(), 'claimed_until' => now()->addMinutes(5)->toDateTimeString()]);

        // Move here with the new path (a repoint on the holding node).
        $this->asNode(self::NODE_A);
        $move = $this->move($id, $dirA2, $user);
        $move->assertStatus(202, $move->getContent());

        $record = $this->projectRow($id);
        $this->assertSame($name, $record['name'], 'the name is kept');
        $this->assertSame(LocationKey::for(self::NODE_A, $dirA2), $record['location_key'], 'the location_key is the new path\'s');
        $this->assertGreaterThan($oldEpoch, (int) $record['holder_epoch'], 'the holder_epoch is higher');
        $this->assertFalse((bool) $record['missing'], 'the missing mark is cleared by the move');

        // One location row on A, at the new path; the old row (at the old
        // path, with the in-flight claim) was replaced and its write is
        // discarded at the fence.
        $this->assertSame(1, DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->count(), 'one location row on A (at the new path)');
        $row = $this->locationRow($id, self::NODE_A);
        $this->assertSame($dirA2, $row['path'], 'the row is at the new path');
        $this->assertNull($row['claim_token'], 'the in-flight claim on the old row is discarded');

        $this->workQueueOnce(); // the first check from the new path
        $this->assertNotNull($row['last_checked_at'] ?? $this->locationRow($id, self::NODE_A)['last_checked_at'], 'the first check runs from the new path');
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
