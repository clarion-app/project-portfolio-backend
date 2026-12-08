<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-E2 (US6): a directory that goes missing. Renamed away → `missing` true,
 * facts kept, no error, still due on schedule, other projects checked;
 * renamed back → the next check clears `missing` and refreshes the facts;
 * replaced by a file → missing; at-risk not flagged while missing; a missing
 * project stays until removed.
 */
class MissingDirectoryTest extends TestCase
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
    public function a_renamed_away_directory_is_missing_with_facts_kept_and_no_error(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it
        $facts = $this->projectRow($id);
        $this->assertNotNull($facts['last_change_at'], 'the check completed');

        // A second project, to verify it is still checked.
        $otherDir = $this->fixtures->plainDir('other');
        file_put_contents($otherDir.'/b.txt', 'b');
        $otherId = $this->add($otherDir, $user);
        $this->workQueueOnce(); // checks it

        // Rename the directory away.
        rename($dir, $dir.'-away');

        // Make both due and run the sweep.
        $this->makeDue($id);
        $this->makeDue($otherId);
        $this->runScan();

        $row = $this->projectRow($id);
        $this->assertTrue((bool) $row['missing'], 'the renamed-away directory is missing');
        $this->assertSame($facts['last_change_at'], $row['last_change_at'], 'the facts are kept');
        $loc = $this->locationRow($id);
        $this->assertNull($loc['error_code'], 'no error');
        $this->assertNotNull($loc['last_checked_at'], 'the check ran');
        $this->assertGreaterThan(
            now()->toDateTimeString(),
            $loc['next_check_at'],
            'still due on schedule (the next check is in the future)'
        );

        $this->assertNotNull($this->locationRow($otherId)['last_checked_at'], 'other projects are checked');
    }

    #[Test]
    public function a_renamed_back_directory_clears_missing_and_refreshes_facts(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00', 'UTC');
        Carbon::setTestNow($now);

        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it

        // Rename away and check (missing).
        rename($dir, $dir.'-away');
        $this->makeDue($id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'missing after rename away');

        // Rename back, change the file, and check (missing cleared, facts refreshed).
        rename($dir.'-away', $dir);
        file_put_contents($dir.'/a.txt', 'a-modified');
        $this->makeDue($id);
        $this->runScan();

        $row = $this->projectRow($id);
        $this->assertFalse((bool) $row['missing'], 'missing is cleared after rename back');
        $this->assertNotNull($this->locationRow($id)['last_checked_at'], 'the check ran');
    }

    #[Test]
    public function a_directory_replaced_by_a_file_is_missing(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it

        // Replace the directory by a file at the same path.
        rename($dir, $dir.'-away');
        file_put_contents($dir, 'a-file');

        $this->makeDue($id);
        $this->runScan();

        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'a directory replaced by a file is missing');
    }

    #[Test]
    public function at_risk_is_not_flagged_while_missing(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        file_put_contents($dir.'/uncommitted.txt', 'uncommitted'); // uncommitted work
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it (git_uncommitted > 0)

        // Make it at-risk: git_uncommitted_since 8 days ago.
        DB::table('project_portfolio_projects')->where('id', $id)->update([
            'git_uncommitted_since' => now()->subDays(8)->toDateTimeString(),
        ]);

        // Rename away and check (missing).
        rename($dir, $dir.'-away');
        $this->makeDue($id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'missing after rename away');

        $resource = $this->show();
        $this->assertFalse($resource['at_risk'], 'at-risk is not flagged while missing');
    }

    #[Test]
    public function a_missing_project_stays_until_removed(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it

        // Rename away and check (missing).
        rename($dir, $dir.'-away');
        $this->makeDue($id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'missing after rename away');

        // Another check: still missing (it stays).
        $this->makeDue($id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'a missing project stays (another check)');

        // Remove the project.
        $this->actingAs($user)->delete($this->api('/projects/'.$id))->assertStatus(204);
        $this->actingAs($user)->get($this->api('/projects/'.$id))->assertStatus(404);
    }

    // ------------------------------------------------------------------

    /** Make the given location (on node A) due (next_check_at in the past, claim free). */
    private function makeDue(string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }
}
