<?php

namespace Tests\Feature\Settings;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\SavesNodeSettings;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A node upgraded with all six settings in its configuration and nothing
 * saved: the state is built through the real paths before anything is
 * saved (projects added under the configured location, checked, described,
 * noted and pulled), and the next scan, describe and pull runs decide
 * exactly as the configuration says, an environment pull interval of 30
 * still used as 60. Reading the settings never writes the settings table.
 */
class NodeSettingsUpgradeTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;
    use SavesNodeSettings;

    private const MODEL = 'model-one';

    private PullRepoBuilder $repos;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);

        // The node's environment, as strings the way it arrives.
        $this->allowRoots($this->repos->root().'/code');
        config([
            'project-portfolio.pull_enabled'           => 'true',
            'project-portfolio.pull_interval_minutes'  => '30',
            'project-portfolio.scan_interval_minutes'  => '20',
            'project-portfolio.describe_per_run_limit' => '3',
            'project-portfolio.describe_daily_limit'   => '50',
        ]);
        mkdir($this->repos->root().'/code', 0700, true);

        $this->start = Carbon::parse('2026-12-10 09:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        try {
            Carbon::setTestNow();
            $this->stopStandIns();
            $this->repos->cleanup();
            $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function with_nothing_saved_every_run_decides_as_the_configuration_says(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $owner = $this->makeUser();

        // Projects added under the configured location and checked.
        $bare = $this->repos->bareRemote('code/remote');
        $clone = $this->repos->clone($bare, 'code/clone');
        $pusher = $this->repos->pusher($bare, 'pusher');
        $cloneId = $this->addAndCheck($clone, $owner);
        $plain = [];
        foreach (['alpha', 'beta', 'gamma', 'delta'] as $i => $name) {
            Carbon::setTestNow($this->start->copy()->addSeconds($i + 1));
            $plain[$name] = $this->addAndCheck($this->plainProject($name), $owner);
        }
        foreach ([$cloneId, ...array_values($plain)] as $id) {
            $this->assertNextCheckAfterLast($id, 20, 'the first check schedules the next 20 minutes on');
        }

        // Described: runs of 3 requests.
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame(3, (int) $this->lane()['run_budget'], 'a run takes the configured 3');
        $this->assertCount(3, $s->requests());
        $this->at(2);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(5, $s->requests());
        foreach ([$cloneId, ...array_values($plain)] as $id) {
            $this->assertNotNull($this->projectRow($id)['description'], 'premise: described');
        }

        // Noted: a change in one project, seen by the scan, gets its note.
        file_put_contents($this->repos->root().'/code/alpha/docs/changed.txt', "Changed.\n");
        $noted = false;
        for ($minute = 21; $minute <= 150 && ! $noted; $minute++) {
            $this->at($minute);
            $this->runScan();
            $this->describeAndWork();
            $noted = $this->notesOf($plain['alpha'], allowEmpty: true) !== [];
        }
        $this->assertTrue($noted, 'premise: the change got its note');
        $this->assertNoFailedJobs();

        // Pulled: first pull times spread over 60 minutes, not 30.
        $this->repos->pushCommits($pusher, 1);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->pullSweep();
        $this->assertSame(
            Carbon::now('UTC')->addSeconds(crc32($cloneId) % 3600)->toDateTimeString(),
            Carbon::parse($this->pullColumns($cloneId)['pull_next_at'])->toDateTimeString(),
            'the first pull time is spread over 60 minutes'
        );
        $this->pullAfter();
        $pull = $this->pullColumns($cloneId);
        $this->assertSame('pulled', $pull['pull_result'], 'premise: pulled');
        $started = Carbon::parse($pull['pull_started_at'], 'UTC');
        $this->assertSame($started->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), 'the next pull 60 minutes on');
        $this->assertSame(60, $this->shownPull($cloneId)['interval_minutes']);
        $this->assertTrue($this->shownPull($cloneId)['node_enabled']);
        $this->assertSame(0, $this->nodeSettingsCount(), 'nothing is saved by reading the settings');

        // The next pull run: not before 60 minutes, then queued and pulled.
        $new = $this->repos->pushCommits($pusher, 1);
        foreach ([30, 45, 59] as $minutes) {
            Carbon::setTestNow($started->copy()->addMinutes($minutes));
            $this->pullSweep();
            $this->assertSame(0, $this->queuedPullJobs(), "{$minutes} minutes after the pull started: not queued");
        }
        Carbon::setTestNow($started->copy()->addMinutes(60));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'queued 60 minutes after the pull started');
        $this->workUntilEmpty();
        $this->assertSame($new, $this->repos->head($clone));

        // The next scan run: each project 20 minutes after its last check.
        $beta = $plain['beta'];
        $last = Carbon::now('UTC')->addMinutes(21)->startOfSecond();
        $this->scanAt($last, $beta);
        Carbon::setTestNow($last->copy()->addMinutes(19));
        $this->runScan();
        $this->assertSame($last->toDateTimeString(), Carbon::parse((string) $this->locationRow($beta)['last_checked_at'])->toDateTimeString(), 'not due before 20 minutes');
        $this->scanAt($last->copy()->addMinutes(20), $beta);
        $this->assertNextCheckAfterLast($beta, 20, 'the next check 20 minutes on');

        // The next describe runs: 3 per run, then the configured 50 a day.
        $fresh = [];
        foreach (['one', 'two', 'three', 'four'] as $name) {
            $fresh[] = $this->addAndCheck($this->plainProject('fresh-'.$name), $owner);
        }
        $before = count($s->requests());
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame(3, (int) $this->lane()['run_budget']);
        $this->assertCount($before + 3, $s->requests(), 'three requests in the run');
        $this->countUpTo(50);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('daily_limit', $this->describe(), 'the configured daily limit of 50 is reached');
        $waiting = array_values(array_filter($fresh, fn (string $id): bool => $this->projectRow($id)['description'] === null));
        $this->assertCount(1, $waiting, 'one fresh project was left for a later run');
        $this->assertSame('daily_limit', $this->shownProject($waiting[0])['summary_pending_reason']['code']);

        // Adding follows the configured location.
        $outside = $this->repos->builder()->plainDir('elsewhere');
        $refused = $this->actingAs($owner)->postJson($this->api('/projects'), ['path' => $outside]);
        $refused->assertStatus(422);
        $this->assertSame('outside_allowed', $refused->json('reason'));
        $this->assertTrue($this->listedProjects($owner)['meta']['adding_enabled']);
        $limits = $this->actingAs($owner)->getJson($this->api('/settings/analysis-model'))->assertStatus(200)->json('limits');
        $this->assertSame(['per_run' => 3, 'per_day' => 50], $limits);

        $this->assertSame(0, $this->nodeSettingsCount(), 'nothing is saved by reading the settings');
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /** A plain project under the configured location: a README and a docs folder. */
    private function plainProject(string $name): string
    {
        $dir = $this->repos->root().'/code/'.$name;
        mkdir($dir.'/docs', 0700, true);
        file_put_contents($dir.'/README.md', 'Marker '.Str::random(12).".\n");
        file_put_contents($dir.'/docs/index.txt', "Index.\n");

        return $dir;
    }

    /** Half a minute into minute $minutes after the start. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->start->copy()->addMinutes($minutes)->addSeconds(30));
    }

    private function assertNextCheckAfterLast(string $id, int $minutes, string $message): void
    {
        $row = $this->locationRow($id);
        $this->assertNotNull($row['last_checked_at'], 'premise: checked');
        $this->assertSame(
            Carbon::parse((string) $row['last_checked_at'], 'UTC')->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse((string) $row['next_check_at'], 'UTC')->toDateTimeString(),
            $message
        );
    }

    /** Ledger rows for removed projects, counted an hour ago, until the node has $total in the last day. */
    private function countUpTo(int $total): void
    {
        $at = Carbon::now('UTC')->subHour();
        $missing = $total - DB::table('project_portfolio_description_requests')->where('node_id', self::NODE_A)->count();
        $this->assertGreaterThan(0, $missing, 'premise: below the daily limit so far');
        for ($i = 0; $i < $missing; $i++) {
            DB::table('project_portfolio_description_requests')->insert([
                'id'         => (string) Str::uuid(),
                'node_id'    => self::NODE_A,
                'attempt_id' => (string) Str::uuid(),
                'project_id' => (string) Str::uuid(),
                'user_id'    => (string) Str::uuid(),
                'counted_at' => $at,
                'created_at' => $at,
            ]);
        }
    }

    private function nodeSettingsCount(): int
    {
        return DB::table('project_portfolio_node_settings')->count();
    }
}
