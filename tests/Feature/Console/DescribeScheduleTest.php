<?php

namespace Tests\Feature\Console;

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The describe sweep's schedule and its command: one
 * `project-portfolio:describe` event every minute, `withoutOverlapping(2)`,
 * next to the unchanged scan event, registered without a query. The command
 * exits 0 and queues nothing on a node with no node id or with no model; it
 * prunes ledger rows older than 48 hours, at most 500 per run; it reads no
 * project directory, starts no git and makes no model request itself.
 */
class DescribeScheduleTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    /** git-logging wrapper logs to remove in tearDown. */
    private array $logPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function the_schedule_runs_the_describe_sweep_every_minute_without_overlapping_next_to_the_unchanged_scan(): void
    {
        $queries = [];
        DB::listen(function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });

        $events = $this->app->make(Schedule::class)->events();

        $this->assertSame([], $queries, 'registering the schedule performs no query');

        $describe = array_values(array_filter($events, static fn ($event) => str_contains((string) $event->command, 'project-portfolio:describe')));
        $this->assertCount(1, $describe, 'one project-portfolio:describe event');
        $this->assertSame('* * * * *', $describe[0]->expression, 'every minute');
        $this->assertTrue($describe[0]->withoutOverlapping, 'withoutOverlapping');
        $this->assertSame(2, $describe[0]->expiresAt, 'withoutOverlapping(2)');

        $scan = array_values(array_filter($events, static fn ($event) => str_contains((string) $event->command, 'project-portfolio:scan')));
        $this->assertCount(1, $scan, 'the scan event is still there, once');
        $this->assertSame('* * * * *', $scan[0]->expression);
        $this->assertTrue($scan[0]->withoutOverlapping);
        $this->assertSame(2, $scan[0]->expiresAt);
        $this->assertTrue($scan[0]->runInBackground);
    }

    #[Test]
    public function with_no_node_id_the_sweep_exits_0_and_queues_nothing(): void
    {
        $this->addAndCheck($this->readmeProject('finch'));
        $this->chosenStandIn();

        $this->asNode('');
        $this->assertSame(0, Artisan::call('project-portfolio:describe'));
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame(0, DB::table('project_portfolio_describe_lanes')->count(), 'no lane');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->count(), 'nothing counted');

        // The same node with its id: the project was ready to be described.
        $this->asNode(self::NODE_A);
        $this->assertSame('queued', $this->describe());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    #[Test]
    public function with_no_model_the_sweep_answers_no_model_and_queues_nothing(): void
    {
        $id = $this->addAndCheck($this->readmeProject('finch'));
        $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: something to describe');

        $this->assertSame('no_model', $this->describe());

        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->count(), 'nothing counted');
    }

    #[Test]
    public function ledger_rows_older_than_48_hours_are_pruned_at_most_500_per_run(): void
    {
        $now = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($now);
        $old = $now->copy()->subHours(48)->subMinute();
        $recent = $now->copy()->subHours(47);
        $rows = [];
        for ($i = 0; $i < 600; $i++) {
            $rows[] = $this->ledgerRow($old->copy()->subSeconds($i));
        }
        for ($i = 0; $i < 3; $i++) {
            $rows[] = $this->ledgerRow($recent);
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('project_portfolio_description_requests')->insert($chunk);
        }

        $this->assertSame('no_model', $this->describe(), 'pruning does not need a model');
        $this->assertSame(100, $this->ledgerOlderThan48Hours($now), '500 pruned in one run');
        $this->assertSame(3, DB::table('project_portfolio_description_requests')->where('counted_at', '>=', $now->copy()->subHours(48))->count(), 'recent rows kept');

        $this->describe();
        $this->assertSame(0, $this->ledgerOlderThan48Hours($now), 'the rest in the next run');
        $this->assertSame(3, DB::table('project_portfolio_description_requests')->count(), 'recent rows kept');
    }

    #[Test]
    public function the_sweep_reads_no_project_directory_and_makes_no_request(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "The finch tool.\n");
        $id = $this->addAndCheck($dir);
        $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: something to describe');
        [$s] = $this->chosenStandIn();

        // From here every git process the package starts is logged.
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
        $log = '/tmp/pp-git-logging-'.substr(hash('sha256', $dir), 0, 20).'.log';
        $this->logPaths[] = $log;
        @unlink($log);

        $this->assertSame('queued', $this->describe(), 'the sweep starts a run');

        $this->assertFileDoesNotExist($log, 'the sweep starts no git process in the project');
        $this->assertSame([], $s->requests(), 'the sweep makes no model request');
        $this->assertSame(1, DB::table('jobs')->count(), 'it only queues the run\'s first job');
    }

    // ------------------------------------------------------------------

    private function readmeProject(string $name): string
    {
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} project.\n");

        return $dir;
    }

    /** @return array<string, mixed> */
    private function ledgerRow(Carbon $countedAt): array
    {
        return [
            'id'         => (string) Str::uuid(),
            'node_id'    => self::NODE_A,
            'attempt_id' => (string) Str::uuid(),
            'project_id' => (string) Str::uuid(),
            'user_id'    => (string) Str::uuid(),
            'counted_at' => $countedAt->toDateTimeString(),
            'created_at' => $countedAt->toDateTimeString(),
        ];
    }

    private function ledgerOlderThan48Hours(Carbon $now): int
    {
        return DB::table('project_portfolio_description_requests')->where('counted_at', '<', $now->copy()->subHours(48))->count();
    }
}
