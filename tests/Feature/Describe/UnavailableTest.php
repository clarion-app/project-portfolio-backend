<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob;
use ClarionApp\ProjectPortfolio\Jobs\DescribeProjectJob;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * Scanning is unaffected by the analysis model: with no model chosen, a
 * server that hangs, a server that cannot be reached for hours, the facts
 * keep updating as before and the project explains why its summary is
 * pending. A broken server is contacted at most once per scan interval and
 * each attempt is counted once; when it comes back every pending project is
 * described within one scan interval. A check the user asks for is never
 * stuck behind a whole run of descriptions.
 *
 * Everything runs through the real paths: the add over HTTP, the scan and
 * describe sweeps through Artisan, the jobs through the database queue and
 * llm-client's real request against stand-in servers.
 */
class UnavailableTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private const UNREACHABLE = 'The model server could not be reached.';

    private ProjectFixtures $fixtures;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->start = Carbon::parse('2026-12-09 12:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function with_no_model_the_facts_update_as_before_and_the_project_waits_for_a_model(): void
    {
        $owner = $this->makeUser();
        $dir = $this->fixtures->gitRepo('unset-project', 'README.md', "An unset project.\n");
        $id = $this->addAndCheck($dir, $owner);

        // Servers exist, one assigned to every conversation role, but none is chosen here.
        $s = $this->standIn();
        $s->register('S', ['model-one']);
        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $owner->id);

        file_put_contents($dir.'/feature.txt', 'more work');
        $this->fixtures->commit($dir, 'Add the second feature');
        $this->scanAt(null, $id);
        $this->settleNoteStartingPoints();

        $this->assertSame('Add the second feature', $this->projectRow($id)['git_last_commit_subject'], 'the facts update as before');
        $this->assertNull($this->locationRow($id)['error_code']);
        $this->assertSame(0, DB::table('jobs')->count(), 'the scan queues nothing');

        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertSame([], $s->requests(), 'no request to any server');
        $this->assertSame([], $decoy->requests(), 'no request to the server assigned to every role');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->count(), 'nothing counted');

        $shown = $this->shownProject($id);
        $this->assertNull($shown['description']);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'no_model', 'message' => self::reasonSentences()['no_model']], $shown['summary_pending_reason']);
        $this->assertSame('unset', $this->listedProjects($owner)['meta']['analysis_model'] ?? null);
    }

    #[Test]
    public function a_hanging_server_does_not_slow_the_scan_or_change_its_facts(): void
    {
        // The same project contents, checked and scanned at the same clock
        // times: once with no model, once with a chosen server that hangs
        // for 60 seconds and a description run already queued for it.
        [$unsetFacts, $unsetSeconds] = $this->scannedFacts('alpha');

        [$hanging] = $this->chosenStandIn([ModelStandIn::delay(60)]);
        [$setFacts, $setSeconds] = $this->scannedFacts('beta', function (): void {
            $this->assertSame('queued', $this->describe(), 'premise: a description run is waiting for the hanging server');
        });

        $this->assertSame($unsetFacts, $setFacts, 'the same facts and location columns as with no model');
        $this->assertLessThan(10.0, $setSeconds, 'the scan does not wait for the model');
        $this->assertLessThan($unsetSeconds + 5.0, $setSeconds, 'the scan returns as fast as with no model');
        $this->assertSame([], $hanging->requests(), 'the scan sends nothing to the model');
    }

    #[Test]
    public function an_unreachable_server_leaves_the_earlier_description_and_says_why(): void
    {
        $dir = $this->fixtures->plainDir('kept');
        file_put_contents($dir.'/README.md', "The first README.\n");
        $id = $this->addAndCheck($dir);
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('The earlier description.')]);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame('The earlier description.', $this->projectRow($id)['description'], 'premise: described');

        file_put_contents($dir.'/README.md', "The second README.\n");
        $this->scanAt($this->start->copy()->addHours(25), $id);
        $this->settleNoteStartingPoints();
        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $shown = $this->shownProject($id);
        $this->assertSame('The earlier description.', $shown['description']['text'] ?? null, 'the earlier description is kept');
        $this->assertSame('The earlier description.', $this->projectRow($id)['description']);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNREACHABLE], $shown['summary_pending_reason']);
        $this->assertSame(self::UNREACHABLE, $this->locationRow($id)['describe_reason']);
        $this->assertCount(1, $s->requests(), 'the unreachable attempt never reached the stand-in');
    }

    #[Test]
    public function a_server_down_for_hours_is_tried_once_per_scan_interval_and_then_catches_up(): void
    {
        $first = $this->fixtures->plainDir('first');
        file_put_contents($first.'/README.md', "The first project.\n");
        $firstId = $this->addAndCheck($first);
        Carbon::setTestNow($this->start->copy()->addSecond());
        $second = $this->fixtures->plainDir('second');
        file_put_contents($second.'/README.md', "The second project.\n");
        $secondId = $this->addAndCheck($second);

        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('Back again.')]);
        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
        $interval = (int) config('project-portfolio.scan_interval_minutes');
        $this->assertSame(15, $interval, 'premise: the default scan interval');

        // Three hours, a minute at a time: scan, describe, work the queue.
        $attempts = [];
        $outcomes = [];
        $sawBackoffReason = false;
        for ($minute = 0; $minute < 180; $minute++) {
            $outcome = $this->minute($minute);
            $outcomes[$minute] = $outcome;
            if ($outcome === 'queued') {
                $attempts[] = $minute;
            }
            if (! $sawBackoffReason && count($attempts) === 1 && $outcome === 'backoff') {
                // One project failed; the other has not been tried yet.
                $failed = $this->locationRow($firstId)['describe_failed_at'] !== null ? $firstId : $secondId;
                $other = $failed === $firstId ? $secondId : $firstId;
                $this->assertSame(['code' => 'last_failed', 'message' => self::UNREACHABLE], $this->shownProject($failed)['summary_pending_reason']);
                $this->assertSame(
                    ['code' => 'server_backoff', 'message' => self::reasonSentences()['server_backoff']],
                    $this->shownProject($other)['summary_pending_reason'],
                    'the other pending project shows the back-off'
                );
                $sawBackoffReason = true;
            }
        }

        $this->assertSame(0, $attempts[0] ?? null, 'the first run starts at once');
        $this->assertGreaterThanOrEqual(10, count($attempts), 'the server is retried throughout the outage');
        for ($i = 1, $n = count($attempts); $i < $n; $i++) {
            $this->assertGreaterThanOrEqual($interval, $attempts[$i] - $attempts[$i - 1], 'at most one attempt per scan interval');
        }
        foreach ($outcomes as $minute => $outcome) {
            if ($outcome !== 'queued') {
                $this->assertSame('backoff', $outcome, "minute {$minute}: the sweep backs off between attempts");
            }
        }
        $this->assertTrue($sawBackoffReason, 'the other project showed the back-off between attempts');

        $ledger = DB::table('project_portfolio_description_requests')->orderBy('counted_at')->pluck('counted_at')
            ->map(fn ($at) => intdiv(Carbon::parse($at, 'UTC')->getTimestamp() - $this->start->getTimestamp(), 60))
            ->all();
        $this->assertSame($attempts, $ledger, 'each attempt is counted once, when it was made');
        $this->assertSame([], $s->requests(), 'premise: nothing reached the stand-in while it was unreachable');

        // The server comes back.
        $server->update(['server_url' => $s->url()]);
        $back = 180;
        for ($minute = $back; $minute <= $back + $interval + 1; $minute++) {
            $this->minute($minute);
        }

        foreach ([$firstId, $secondId] as $id) {
            $shown = $this->shownProject($id);
            $this->assertSame('Back again.', $shown['description']['text'] ?? null, 'described within one scan interval of the server\'s return');
            $this->assertFalse($shown['summary_pending']);
        }
        $this->assertCount(2, $s->requests(), 'one request per pending project');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_check_asked_for_during_a_run_is_not_queued_behind_the_whole_run(): void
    {
        $owner = $this->makeUser();
        $ids = [];
        foreach (['one', 'two', 'three'] as $i => $name) {
            Carbon::setTestNow($this->start->copy()->addSeconds($i));
            $dir = $this->fixtures->plainDir($name);
            file_put_contents($dir.'/README.md', "Project {$name}.\n");
            $ids[] = $this->addAndCheck($dir, $owner);
        }
        [$s] = $this->chosenStandIn([ModelStandIn::delay(2, 'Slowly described.')]);

        // Each job the worker starts, with how many model requests had been
        // made by then; "check now" is pressed while the first link runs.
        $started = [];
        $pressed = false;
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$started, &$pressed, $s, $owner, $ids): void {
            $started[] = [$event->job->resolveName(), count($s->requests())];
            if (! $pressed && $event->job->resolveName() === DescribeProjectJob::class) {
                $pressed = true;
                $this->actingAs($owner)->postJson($this->api('/projects/'.$ids[2].'/check'))->assertStatus(202);
            }
        });

        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->workQueueOnce();

        $this->assertTrue($pressed, 'premise: check now was pressed during the first description job');
        $this->assertSame([DescribeProjectJob::class, 0], $started[0] ?? null);
        $this->assertSame([CheckProjectJob::class, 1], $started[1] ?? null, 'the next job is the check, after only the first description');

        $this->workUntilEmpty();
        // The run's last link finds nothing left and ends the run.
        $this->assertSame(
            [DescribeProjectJob::class, CheckProjectJob::class, DescribeProjectJob::class, DescribeProjectJob::class, DescribeProjectJob::class],
            array_column($started, 0),
            'the rest of the run follows the check'
        );
        $this->assertCount(3, $s->requests(), 'one request per project');
        foreach ($ids as $id) {
            $this->assertSame('Slowly described.', $this->projectRow($id)['description']);
        }
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /** One minute of the outage: the clock moved, a scan, a describe sweep and the queue worked. */
    private function minute(int $minute): string
    {
        Carbon::setTestNow($this->start->copy()->addMinutes($minute)->addSeconds(30));
        $this->runScan();
        $outcome = $this->describe();
        $this->workUntilEmpty();

        return $outcome;
    }

    /**
     * Add and check a plain project named $name, change it a minute later,
     * run $between, then time one scan sweep at 16 minutes. Returns the
     * project's facts and its location row (without its ids, path and name)
     * and the scan's wall time.
     *
     * @return array{0: array<string, mixed>, 1: float}
     */
    private function scannedFacts(string $name, ?callable $between = null): array
    {
        $mtime = $this->start->getTimestamp() - 3600;
        Carbon::setTestNow($this->start);
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The same project.\n");
        file_put_contents($dir.'/main.php', '<?php echo 1;');
        touch($dir.'/README.md', $mtime);
        touch($dir.'/main.php', $mtime);
        touch($dir, $mtime);
        $id = $this->addAndCheck($dir);

        Carbon::setTestNow($this->start->copy()->addMinute());
        file_put_contents($dir.'/lib.php', '<?php echo 2;');
        touch($dir.'/lib.php', $mtime + 60);
        touch($dir, $mtime + 60);
        if ($between !== null) {
            $between();
        }

        $at = $this->start->copy()->addMinutes(16);
        Carbon::setTestNow($at);
        $began = microtime(true);
        $this->runScan();
        $seconds = microtime(true) - $began;
        $this->assertSame($at->toDateTimeString(), Carbon::parse($this->locationRow($id)['last_checked_at'])->toDateTimeString(), 'premise: the sweep checked it');

        $project = $this->projectRow($id);
        $location = $this->locationRow($id);
        foreach (['id', 'user_id', 'name', 'directory_name', 'location_key'] as $key) {
            unset($project[$key]);
        }
        foreach (['project_id', 'path', 'path_hash', 'claim_token'] as $key) {
            unset($location[$key]);
        }

        return [['project' => $project, 'location' => $location], $seconds];
    }
}
