<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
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

    /** Make the given location (on $nodeId) due (next_check_at in the past, claim free). */
    private function makeDue(string $id, string $nodeId): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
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
