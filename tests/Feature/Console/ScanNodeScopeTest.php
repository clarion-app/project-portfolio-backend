<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-C2 (first part): only locations whose `node_id` is this node are
 * candidates. A second node's row in the same database is untouched and
 * its git never starts; a null node id exits 0 and claims nothing.
 */
class ScanNodeScopeTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    /** The wrapper log paths this test reads, removed in tearDown. */
    private array $logPaths = [];

    /** The wrapper logs present before the test; any other one is this test's and removed in tearDown. */
    private array $logsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->logsBefore = glob('/tmp/pp-git-logging-*.log') ?: [];
        $this->allowRoots($this->fixtures->root());
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        // A call made from a directory the test did not remember (the
        // wrapper derives the log name from its working directory).
        foreach (array_diff(glob('/tmp/pp-git-logging-*.log') ?: [], $this->logsBefore) as $log) {
            @unlink($log);
        }
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_only_this_nodes_locations_are_candidates_and_their_git_never_starts(): void
    {
        // A git repository on this node (A).
        $dirA = $this->fixtures->gitRepo('repo-a');
        $idA = $this->add($dirA); // as node A (the default)

        // A git repository on the second node (B).
        $this->asNode(self::NODE_B);
        $dirB = $this->fixtures->gitRepo('repo-b');
        $idB = $this->add($dirB); // as node B
        $this->asNode(self::NODE_A); // back to node A

        $this->makeDue($idA, self::NODE_A);
        $this->makeDue($idB, self::NODE_B);
        $this->rememberLog($dirA);
        $this->rememberLog($dirB);

        $this->runScan(); // as node A

        $this->assertNotNull($this->locationRow($idA, self::NODE_A)['last_checked_at'], "node A's project is checked");
        $rowB = $this->locationRow($idB, self::NODE_B, allowEmpty: true);
        $this->assertNull($rowB['last_checked_at'], "node B's project is untouched");
        $this->assertWrapperLogEmpty($dirB, "node B's git is never started");
    }

    public function test_a_null_node_id_exits_0_and_claims_nothing(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $id = $this->add($dir);
        $this->makeDue($id, self::NODE_A);
        $this->rememberLog($dir);

        $this->asNode(''); // a null node id
        $exit = $this->runScan();

        $this->assertSame(0, $exit, 'a null node id exits 0');
        $row = $this->locationRow($id, self::NODE_A, allowEmpty: true);
        $this->assertNull($row['claim_token'], 'nothing is claimed');
        $this->assertNull($row['last_checked_at'], 'no check ran');
        $this->assertWrapperLogEmpty($dir, 'git is never started');
    }

    // ------------------------------------------------------------------
    // Q-C2 orphan part (T081): a removal on the other node leaves this
    // node's location row, which the next scan deletes before picking
    // candidates; a re-add before that scan is accepted at once.

    public function test_a_removal_on_another_node_leaves_a_location_row_that_the_scan_deletes(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on node A
        $this->rememberLog($dir);
        @unlink($this->logPathFor($dir)); // fresh log (the add's check already wrote to it)

        // A removal on node B: the record is trashed and A's location row
        // is left (a removal deletes only the removing node's row).
        DB::table('project_portfolio_projects')->where('id', $id)->update(['deleted_at' => Carbon::now('UTC')->toDateTimeString()]);
        $this->assertNotNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s location row is left (an orphan)');

        // A's next scan deletes it before picking candidates.
        $this->runScan();

        $this->assertNull($this->locationRow($id, self::NODE_A, allowEmpty: true), 'A\'s next scan deletes the orphan row');
        $this->assertWrapperLogEmpty($dir, 'no file is touched and git is never started');
    }

    public function test_a_re_add_before_the_scan_is_accepted_at_once_as_a_new_project(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on node A

        // A removal on node B: the record is trashed and A's location row
        // is left (an orphan).
        DB::table('project_portfolio_projects')->where('id', $id)->update(['deleted_at' => Carbon::now('UTC')->toDateTimeString()]);

        // Before that scan, re-adding the same path on A is accepted at
        // once as a new project (the orphan row is dropped inline).
        $reAdd = $this->actingAs($user)->post($this->api('/projects'), ['path' => $dir]);
        $reAdd->assertStatus(201, $reAdd->getContent());
        $newId = (string) $reAdd->json('id');
        $this->assertNotSame($id, $newId, 'the re-add is a new project');

        // The orphan row was dropped inline: one location row for the path.
        $this->assertSame(1, DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('path_hash', hash('sha256', $dir))->count(), 'the orphan row was dropped inline');
    }

    // ------------------------------------------------------------------
    // Q-C2 rest (T092): the holder clean-up, before candidates. A Superseded
    // row is dropped (MoveOldNodeTest); a HoldsStale row is reasserted — the
    // record's holder triple is restored from this node's row.

    public function test_a_holds_stale_row_is_reasserted_before_candidates(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on node A

        $row = $this->locationRow($id, self::NODE_A);
        $rowEpoch = (int) $row['holder_epoch'];
        $rowKey = LocationKey::for(self::NODE_A, $dir);

        // A stale publish: the record now names B (another node) with a lower
        // epoch than A's row. A's row is HoldsStale (the record shows an older
        // claim than the one A holds).
        DB::table('project_portfolio_projects')->where('id', $id)->update([
            'node_id'      => self::NODE_B,
            'location_key' => LocationKey::for(self::NODE_B, $this->fixtures->plainDir('code-b')),
            'holder_epoch' => $rowEpoch - 1,
        ]);

        // A's row is not due (isolate the reassert from a check).
        $this->makeNotDue($id, self::NODE_A);

        $this->runScan(); // A's next sweep

        $record = $this->projectRow($id);
        $this->assertSame(self::NODE_A, $record['node_id'], 'the reassert restores the record to A');
        $this->assertSame($rowKey, $record['location_key'], 'the reassert restores the record\'s location_key');
        $this->assertSame($rowEpoch, (int) $record['holder_epoch'], 'the reassert restores the record\'s holder_epoch');
    }

    // ------------------------------------------------------------------

    /** Make the given location (on $nodeId) due (next_check_at in the past, claim free). */
    private function makeDue(string $id, string $nodeId): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }

    /** Make the given location (on $nodeId) not due (next_check_at in the future). */
    private function makeNotDue(string $id, string $nodeId): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->addMinutes(15)->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }

    private function rememberLog(string $dir): void
    {
        $this->logPaths[] = $this->logPathFor($dir);
    }

    /** The wrapper log for a call whose cwd is $cwd (the fallback derives it from $PWD). */
    private function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    private function assertWrapperLogEmpty(string $dir, string $message): void
    {
        $log = $this->logPathFor($dir);
        $this->assertFalse(is_file($log) && filesize($log) > 0, $message);
    }
}
