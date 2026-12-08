<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Scan\RunClock;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\StepRunClock;
use Tests\TestCase;

/**
 * Q-C1: the run's 45-second budget, driven with a stepping `RunClock`
 * bound in the container. The sweep checks the clock before starting each
 * check, so with a step of S the run starts checks while N*S < 45: with a
 * step of 10 it starts four. Unreached projects keep their `next_check_at`
 * and are taken first next run (the order is `next_check_at` then
 * `project_id`); one project throwing (a corrupt repository) does not stop
 * the others.
 */
class ScanRunLimitTest extends TestCase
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

    public function test_the_run_stops_starting_checks_at_45_seconds(): void
    {
        $this->bindStepClock(10); // step 10: checks while N*10 < 45 → four checks
        $ids = $this->addDueProjects(5);

        $this->runScan();

        $checked = 0;
        foreach ($ids as $id) {
            $row = $this->locationRow($id, self::NODE_A, allowEmpty: true);
            if ($row !== null && $row['last_checked_at'] !== null) {
                $checked++;
            }
        }
        $this->assertSame(4, $checked, 'the run starts four checks (10, 20, 30, 40 < 45) and stops');
    }

    public function test_unreached_projects_keep_their_next_check_at_and_are_taken_first_next_run(): void
    {
        $this->bindStepClock(10); // four checks
        $ids = $this->addDueProjects(5);
        $dueValue = $this->locationRow($ids[0])['next_check_at']; // all five share the due value
        $this->runScan();

        // Exactly one is unreached; it kept its next_check_at (still the due value,
        // so it remains due — the first run checked the other four only).
        $unreached = null;
        foreach ($ids as $id) {
            $row = $this->locationRow($id, self::NODE_A, allowEmpty: true);
            if ($row !== null && $row['last_checked_at'] === null) {
                $unreached = $id;
            }
        }
        $this->assertNotNull($unreached, 'exactly one project is unreached');
        $this->assertSame($dueValue, $this->locationRow($unreached)['next_check_at'], 'the unreached project kept its next_check_at (still the due value)');
        $this->assertNull($this->locationRow($unreached)['last_checked_at'], 'the unreached project was not checked');

        // Next run (a step that allows one check): the unreached project,
        // with the earliest next_check_at, is taken first.
        $this->bindStepClock(30); // 30 < 45 (one check); 60 is not < 45
        $this->runScan();

        $this->assertNotNull($this->locationRow($unreached)['last_checked_at'], 'the unreached project is taken first next run');
    }

    public function test_the_order_is_next_check_at_then_project_id(): void
    {
        $this->bindStepClock(30); // one check
        $dirA = $this->fixtures->plainDir('a');
        file_put_contents($dirA.'/a.txt', 'a');
        $idA = $this->add($dirA);
        $dirB = $this->fixtures->plainDir('b');
        file_put_contents($dirB.'/b.txt', 'b');
        $idB = $this->add($dirB);

        // $idA is due earlier than $idB.
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $idA)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinutes(2)->toDateTimeString()]);
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $idB)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $idA)
            ->update(['claim_token' => null, 'claimed_until' => null]);

        $this->runScan();

        $this->assertNotNull($this->locationRow($idA)['last_checked_at'], 'the earlier next_check_at is checked first');
        $rowB = $this->locationRow($idB, self::NODE_A, allowEmpty: true);
        $this->assertNull($rowB['last_checked_at'], 'the later next_check_at is not checked (one check)');
    }

    public function test_the_order_tiebreaks_on_project_id(): void
    {
        $this->bindStepClock(30); // one check
        $dirA = $this->fixtures->plainDir('a');
        file_put_contents($dirA.'/a.txt', 'a');
        $idA = $this->add($dirA);
        $dirB = $this->fixtures->plainDir('b');
        file_put_contents($dirB.'/b.txt', 'b');
        $idB = $this->add($dirB);

        // Both due at the same time: the smaller project_id goes first.
        $same = Carbon::now('UTC')->subMinute()->toDateTimeString();
        foreach ([$idA, $idB] as $id) {
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)
                ->update(['next_check_at' => $same, 'claim_token' => null, 'claimed_until' => null]);
        }

        $this->runScan();

        [$first, $second] = strcmp($idA, $idB) < 0 ? [$idA, $idB] : [$idB, $idA];
        $this->assertNotNull($this->locationRow($first)['last_checked_at'], 'the smaller project_id is checked first');
        $rowSecond = $this->locationRow($second, self::NODE_A, allowEmpty: true);
        $this->assertNull($rowSecond['last_checked_at'], 'the larger project_id is not checked (one check)');
    }

    public function test_one_project_throwing_does_not_stop_the_others(): void
    {
        $this->bindStepClock(10); // four checks
        $good1 = $this->fixtures->plainDir('g1');
        file_put_contents($good1.'/a.txt', 'a');
        $id1 = $this->add($good1);
        $corrupt = $this->fixtures->gitRepo('corrupt');
        file_put_contents($corrupt.'/.git/HEAD', str_repeat('0', 40)."\n"); // corrupt
        $id2 = $this->add($corrupt);
        $good2 = $this->fixtures->plainDir('g2');
        file_put_contents($good2.'/b.txt', 'b');
        $id3 = $this->add($good2);
        $good3 = $this->fixtures->plainDir('g3');
        file_put_contents($good3.'/c.txt', 'c');
        $id4 = $this->add($good3);

        $this->makeDue([$id1, $id2, $id3, $id4]);
        $this->runScan();

        $this->assertNotNull($this->locationRow($id1)['last_checked_at'], 'the first good project is checked');
        $this->assertNotNull($this->locationRow($id2)['last_checked_at'], 'the corrupt project is checked (and records the error)');
        $this->assertSame('git_failed', $this->locationRow($id2)['error_code'], 'the corrupt project records git_failed');
        $this->assertNotNull($this->locationRow($id3)['last_checked_at'], 'the failure does not stop the others');
        $this->assertNotNull($this->locationRow($id4)['last_checked_at'], 'the failure does not stop the others');
    }

    // ------------------------------------------------------------------

    /** Bind a stepping RunClock (step $step) in the container. */
    private function bindStepClock(float $step): StepRunClock
    {
        $clock = new StepRunClock($step);
        $this->app->instance(RunClock::class, $clock);

        return $clock;
    }

    /** Add $count plain-directory projects and make their locations due. */
    private function addDueProjects(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $dir = $this->fixtures->plainDir('plain-'.$i);
            file_put_contents($dir.'/a.txt', 'a');
            $ids[] = $this->add($dir);
        }
        $this->makeDue($ids);

        return $ids;
    }

    /** Make the given locations due (next_check_at in the past, claim free). */
    private function makeDue(array $ids): void
    {
        $past = Carbon::now('UTC')->subMinute()->toDateTimeString();
        foreach ($ids as $id) {
            DB::table('project_portfolio_locations')
                ->where('node_id', self::NODE_A)
                ->where('project_id', $id)
                ->update(['next_check_at' => $past, 'claim_token' => null, 'claimed_until' => null]);
        }
    }
}
