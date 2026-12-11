<?php

namespace Tests\Feature\Settings;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\SavesNodeSettings;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Every place that reads one of the six node settings follows the value
 * saved for this node, and with nothing saved follows the node's
 * configuration exactly as before.
 *
 * One case per reader, each driven through the real path: adds and moves
 * over HTTP, the scan, describe and pull sweeps through Artisan, every job
 * through the database queue, and the results read back from the rows and
 * over HTTP. The saved value is written to the node's own settings row,
 * and always differs from the configuration, so a reader that still
 * follows the configuration fails its case.
 */
class ReadersFollowSavedValuesTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;
    use SavesNodeSettings;

    private const MODEL = 'model-one';

    private PullRepoBuilder $repos;

    private Carbon $start;

    /** @var list<string> directories outside the run root to remove at the end */
    private array $outside = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        config([
            'project-portfolio.scan_interval_minutes'  => 15,
            'project-portfolio.describe_per_run_limit' => 20,
            'project-portfolio.describe_daily_limit'   => 200,
            'project-portfolio.pull_enabled'           => true,
            'project-portfolio.pull_interval_minutes'  => 60,
        ]);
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
            foreach ($this->outside as $dir) {
                (new Process(['rm', '-rf', $dir]))->run();
            }
            $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        } finally {
            parent::tearDown();
        }
    }

    // ------------------------------------------------------------------
    // Allowed locations
    // ------------------------------------------------------------------

    #[Test]
    public function adding_a_project_follows_the_saved_locations(): void
    {
        $configured = $this->dir('configured');
        $saved = $this->dir('saved');
        $this->allowRoots($configured);
        $user = $this->makeUser();

        // Nothing saved: the configured location allows, the other does not.
        $this->postProject($this->dir('configured/one'), $user)->assertStatus(201);
        $this->assertSame('outside_allowed', $this->postProject($this->dir('saved/one'), $user)->assertStatus(422)->json('reason'));

        // Saved: only the saved location allows.
        $this->saveAllowedLocations($saved);
        $this->postProject($this->dir('saved/two'), $user)->assertStatus(201);
        $this->assertSame('outside_allowed', $this->postProject($this->dir('configured/two'), $user)->assertStatus(422)->json('reason'), 'the configured location no longer allows');

        // A saved empty list allows nothing.
        $this->saveAllowedLocations();
        $this->assertSame('no_allowed_locations', $this->postProject($this->dir('saved/three'), $user)->assertStatus(422)->json('reason'));
        $this->assertSame('no_allowed_locations', $this->postProject($this->dir('configured/three'), $user)->assertStatus(422)->json('reason'));
    }

    #[Test]
    public function moving_a_project_follows_the_saved_locations(): void
    {
        $this->allowRoots($this->dir('configured'));
        $user = $this->makeUser();
        $id = $this->addAndCheck($this->dir('configured/project'), $user);
        $target = $this->dir('saved/project');

        $refused = $this->moveProject($id, $target, $user)->assertStatus(422);
        $this->assertSame('outside_allowed', $refused->json('reason'), 'nothing saved: the configured locations decide');

        $this->saveAllowedLocations($this->repos->root().'/saved');
        $this->moveProject($id, $target, $user)->assertStatus(202);
        $this->assertSame($target, $this->locationRow($id)['path'], 'moved under the saved location');
    }

    #[Test]
    public function a_check_follows_the_saved_locations(): void
    {
        $this->allowRoots($this->dir('configured'));
        $id = $this->addAndCheck($this->dir('configured/project'));
        $this->assertNull($this->locationRow($id)['error_code'], 'nothing saved: the configured location allows the check');

        $this->saveAllowedLocations($this->dir('saved'));
        $this->dueScan($id);

        $this->assertSame('outside_allowed', $this->locationRow($id)['error_code'], 'the saved list no longer covers the project');
        $this->assertNotNull($this->projectRow($id), 'the project is kept');
    }

    /** @return array<string, array{0: string}> */
    public static function repositoryDataOutside(): array
    {
        return [
            'git dir named by a .git file' => ['gitfile'],
            'alternates'                   => ['alternates'],
        ];
    }

    #[Test]
    #[DataProvider('repositoryDataOutside')]
    public function a_checks_repository_data_follows_the_saved_locations(string $shape): void
    {
        $allowed = $this->dir('allowed');
        $outside = $this->repos->builder()->repo('outside');
        if ($shape === 'gitfile') {
            $dir = $this->dir('allowed/repo');
            file_put_contents($dir.'/.git', "gitdir: {$outside}/.git\n");
        } else {
            $dir = $this->repos->builder()->repo('allowed/repo');
            file_put_contents($dir.'/.git/objects/info/alternates', $outside.'/.git/objects'."\n");
        }
        $this->allowRoots($allowed);

        $id = $this->addAndCheck($dir);
        $this->assertSame('git_outside_allowed', $this->locationRow($id)['error_code'], 'nothing saved: the data lies outside the configured location');

        $this->saveAllowedLocations($allowed, $outside);
        $this->dueScan($id);

        $this->assertNull($this->locationRow($id)['error_code'], 'the saved list covers the repository data');
        $this->assertSame('git', $this->projectRow($id)['kind']);
    }

    #[Test]
    public function a_pulls_repository_data_follows_the_saved_locations(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $pusher = $this->repos->pusher($remote);
        $id = $this->addPullRepo($this->repos, $dir);
        $outside = sys_get_temp_dir().'/pp-saved-outside-'.bin2hex(random_bytes(6));
        $this->outside[] = $outside;
        mkdir($outside);
        rename($dir.'/.git', $outside.'/repo.git');
        file_put_contents($dir.'/.git', 'gitdir: '.$outside."/repo.git\n");
        $this->repos->pushCommits($pusher, 1);

        $this->firstPull();
        $this->assertSame('git_outside_allowed', $this->pullColumns($id)['pull_result'], 'nothing saved: the data lies outside the configured location');

        $this->saveAllowedLocations($this->repos->root(), $outside);
        $this->pullAfter();

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'the saved list covers the repository data');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_local_remote_follows_the_saved_locations(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $pusher = $this->repos->pusher($remote);
        $this->allowRoots($dir);
        $id = $this->addAndCheck($dir);
        $this->repos->pushCommits($pusher, 1);

        $this->firstPull();
        $this->assertSame('unsupported_remote', $this->pullColumns($id)['pull_result'], 'nothing saved: the remote lies outside the configured location');

        $this->saveAllowedLocations($dir, $remote);
        $this->pullAfter(24 * 60);

        $this->assertSame('pulled', $this->pullColumns($id)['pull_result'], 'the saved list covers the local remote');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function adding_enabled_follows_the_saved_locations(): void
    {
        $user = $this->makeUser();
        $this->allowRoots();
        $this->assertFalse($this->listedProjects($user)['meta']['adding_enabled'], 'nothing saved, nothing configured');

        $this->saveAllowedLocations($this->dir('saved'));
        $this->assertTrue($this->listedProjects($user)['meta']['adding_enabled'], 'a saved location exists');

        $this->allowRoots($this->dir('configured'));
        $this->saveAllowedLocations();
        $this->assertFalse($this->listedProjects($user)['meta']['adding_enabled'], 'a saved empty list wins over the configured location');
    }

    // ------------------------------------------------------------------
    // Scan interval
    // ------------------------------------------------------------------

    /** @return array<string, array{0: ?int, 1: int}> saved interval, interval in effect */
    public static function scanIntervals(): array
    {
        return [
            'nothing saved' => [null, 25],
            'saved 40'      => [40, 40],
        ];
    }

    #[Test]
    #[DataProvider('scanIntervals')]
    public function the_next_check_follows_the_saved_scan_interval(?int $saved, int $minutes): void
    {
        config(['project-portfolio.scan_interval_minutes' => 25]);
        $this->allowRoots($this->repos->root());
        $id = $this->addAndCheck($this->dir('project'));
        if ($saved !== null) {
            $this->saveNodeSettings(['scan_interval_minutes' => $saved]);
        }

        $at = $this->start->copy()->addMinutes(26);
        $this->scanAt($at, $id);

        $this->assertSame(
            $at->copy()->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse($this->locationRow($id)['next_check_at'])->toDateTimeString(),
            "the next check is {$minutes} minutes after this one"
        );
    }

    #[Test]
    #[DataProvider('scanIntervals')]
    public function the_description_back_off_follows_the_saved_scan_interval(?int $saved, int $minutes): void
    {
        config(['project-portfolio.scan_interval_minutes' => 25]);
        $this->pendingDescriptions(1);
        [, $server] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
        if ($saved !== null) {
            $this->saveNodeSettings(['scan_interval_minutes' => $saved]);
        }

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());

        $lane = $this->lane();
        $this->assertSame('server_failed', $lane['run_end_reason'], 'premise: the server failed');
        $this->assertSame(
            Carbon::now('UTC')->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse($lane['backoff_until'])->toDateTimeString(),
            "the node backs off for {$minutes} minutes"
        );
        $this->assertNoFailedJobs();
    }

    #[Test]
    #[DataProvider('scanIntervals')]
    public function the_note_back_off_follows_the_saved_scan_interval(?int $saved, int $minutes): void
    {
        config(['project-portfolio.scan_interval_minutes' => 25]);
        $this->allowRoots($this->repos->root());
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')], self::MODEL, [self::MODEL]);
        $dir = $this->repos->builder()->repo('noted');
        $id = $this->addAndCheck($dir);
        $this->describedFirst($id, $s);
        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
        $this->repos->builder()->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(Carbon::now('UTC')->addMinutes(26), $id);
        if ($saved !== null) {
            $this->saveNodeSettings(['scan_interval_minutes' => $saved]);
        }

        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertNotNull($this->locationRow($id)['note_failed_at'], 'premise: the note attempt failed');
        $lane = $this->lane();
        $this->assertSame('server_failed', $lane['run_end_reason']);
        $this->assertSame(
            Carbon::now('UTC')->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse($lane['backoff_until'])->toDateTimeString(),
            "the node backs off for {$minutes} minutes"
        );
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------
    // Model requests per run and per day
    // ------------------------------------------------------------------

    /** @return array<string, array{0: ?int, 1: int}> saved per run, per run in effect */
    public static function perRunLimits(): array
    {
        return [
            'nothing saved' => [null, 4],
            'saved 2'       => [2, 2],
        ];
    }

    #[Test]
    #[DataProvider('perRunLimits')]
    public function a_run_takes_the_saved_per_run_limit(?int $saved, int $perRun): void
    {
        config(['project-portfolio.describe_per_run_limit' => 4]);
        $this->pendingDescriptions(6);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        if ($saved !== null) {
            $this->saveNodeSettings(['requests_per_run' => $saved]);
        }

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertSame($perRun, (int) $this->lane()['run_budget'], 'the run takes the limit in effect');
        $this->assertSame($perRun, (int) $this->lane()['run_sent']);
        $this->assertCount($perRun, $s->requests());
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason']);
    }

    /** @return array<string, array{0: ?int, 1: string}> saved per day, the sweep's outcome */
    public static function startGates(): array
    {
        return [
            'nothing saved' => [null, 'queued'],
            'saved 3'       => [3, 'daily_limit'],
        ];
    }

    #[Test]
    #[DataProvider('startGates')]
    public function the_start_of_a_run_follows_the_saved_daily_limit(?int $saved, string $outcome): void
    {
        $this->pendingDescriptions(1);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $this->counted(3, $this->start->copy()->subHour());
        if ($saved !== null) {
            $this->saveNodeSettings(['requests_per_day' => $saved]);
        }

        $this->at(1);
        $this->assertSame($outcome, $this->describeAndWork());
        $this->assertCount($outcome === 'queued' ? 1 : 0, $s->requests());
    }

    /** @return array<string, array{0: ?int, 1: int, 2: string}> saved per day, requests made, how the run ends */
    public static function perJobGates(): array
    {
        return [
            'nothing saved' => [null, 5, 'nothing'],
            'saved 2'       => [2, 2, 'daily_limit'],
        ];
    }

    #[Test]
    #[DataProvider('perJobGates')]
    public function a_run_stops_at_the_saved_daily_limit_and_shows_it_as_the_reason(?int $saved, int $made, string $end): void
    {
        $ids = $this->pendingDescriptions(5);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        if ($saved !== null) {
            $this->saveNodeSettings(['requests_per_day' => $saved]);
        }

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertCount($made, $s->requests());
        $this->assertSame($end, $this->lane()['run_end_reason']);
        foreach (array_slice($ids, $made) as $id) {
            $shown = $this->shownProject($id);
            $this->assertTrue($shown['summary_pending'], 'held back by the daily limit');
            $this->assertSame('daily_limit', $shown['summary_pending_reason']['code']);
        }
        $this->assertNoFailedJobs();
    }

    /** @return array<string, array{0: ?string, 1: string}> the column saved as 0 (none: nothing saved), the sweep's outcome */
    public static function zeroLimits(): array
    {
        return [
            'nothing saved'    => [null, 'queued'],
            'per run saved 0'  => ['requests_per_run', 'limits_zero'],
            'per day saved 0'  => ['requests_per_day', 'limits_zero'],
        ];
    }

    #[Test]
    #[DataProvider('zeroLimits')]
    public function a_saved_limit_of_zero_turns_descriptions_and_notes_off(?string $column, string $outcome): void
    {
        $this->allowRoots($this->repos->root());
        [$s] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')], self::MODEL, [self::MODEL]);
        $dir = $this->repos->builder()->repo('noted');
        $owed = $this->addAndCheck($dir);
        $this->describedFirst($owed, $s);
        $this->repos->builder()->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $owed);
        $fresh = $this->pendingDescriptions(1, Carbon::now('UTC'))[0];
        if ($column !== null) {
            $this->saveNodeSettings([$column => 0]);
        }
        $before = count($s->requests());

        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame($outcome, $this->describe());

        if ($outcome === 'limits_zero') {
            $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
            $this->assertCount($before, $s->requests(), 'no request of either kind');
            foreach ([$owed, $fresh] as $id) {
                $shown = $this->shownProject($id);
                $this->assertTrue($shown['summary_pending']);
                $this->assertSame('limits_zero', $shown['summary_pending_reason']['code']);
            }
        } else {
            $this->workUntilEmpty();
            $this->assertSame($before + 2, count($s->requests()), 'the note and the description are both asked for');
            $this->assertNoFailedJobs();
        }
    }

    #[Test]
    public function the_analysis_settings_show_the_saved_limits(): void
    {
        config(['project-portfolio.describe_per_run_limit' => 11, 'project-portfolio.describe_daily_limit' => 111]);
        $user = $this->makeUser();

        $this->assertSame(['per_run' => 11, 'per_day' => 111], $this->analysisSettings($user)['limits'], 'nothing saved: the configured limits');

        $this->saveNodeSettings(['requests_per_run' => 7, 'requests_per_day' => 77]);
        $this->assertSame(['per_run' => 7, 'per_day' => 77], $this->analysisSettings($user)['limits'], 'the saved limits');
    }

    // ------------------------------------------------------------------
    // Pulling on the node
    // ------------------------------------------------------------------

    /** @return array<string, array{0: bool, 1: ?bool, 2: bool}> configured, saved, pulling in effect */
    public static function switches(): array
    {
        return [
            'configured on, nothing saved'  => [true, null, true],
            'configured on, saved off'      => [true, false, false],
            'configured off, nothing saved' => [false, null, false],
            'configured off, saved on'      => [false, true, true],
        ];
    }

    #[Test]
    #[DataProvider('switches')]
    public function the_pull_sweep_follows_the_saved_switch(bool $configured, ?bool $saved, bool $enabled): void
    {
        [, $id] = $this->cloneWithCommitWaiting();
        $this->setSwitch($configured, $saved);

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->pullSweep();

        $this->assertSame($enabled ? 1 : 0, $this->queuedPullJobs(), $enabled ? 'the due pull is queued' : 'nothing is queued');
        if ($enabled) {
            $this->workUntilEmpty();
            $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        }
        $this->assertNoFailedJobs();
    }

    #[Test]
    #[DataProvider('switches')]
    public function the_pull_actions_and_state_follow_the_saved_switch(bool $configured, ?bool $saved, bool $enabled): void
    {
        [, $id] = $this->cloneWithCommitWaiting();
        $this->setSwitch($configured, $saved);

        $pull = $this->shownPull($id);
        $this->assertSame($enabled, $pull['node_enabled']);
        if ($enabled) {
            $this->assertNotSame('off_node', $pull['state']);
            $this->putPulling($id, true)->assertStatus(200);
            $this->postPullNow($id)->assertStatus(202);
            $this->assertSame(1, $this->queuedPullJobs(), 'Pull now queued the pull');
        } else {
            $this->assertSame('off_node', $pull['state']);
            $this->assertFalse($pull['can_pull_now']);
            foreach ([$this->putPulling($id, false), $this->postPullNow($id)] as $response) {
                $response->assertStatus(409);
                $this->assertSame('pulling_off_node', $response->json('reason'));
            }
            $this->assertSame(0, DB::table('jobs')->count(), 'the refused Pull now queued nothing');
            $this->assertTrue((bool) $this->pullColumns($id)['pull_enabled'], 'the refused switch changed nothing');
        }
    }

    #[Test]
    #[DataProvider('switches')]
    public function sharing_a_fetch_only_change_follows_the_saved_switch(bool $configured, ?bool $saved, bool $enabled): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->setSwitch($configured, $saved);
        $opened = $this->openTheHour($dir, $id);

        $this->repos->pushCommits($pusher, 1);
        $fetch = $this->repos->plainGit($dir, ['fetch', '-q', 'origin']);
        $this->assertTrue($fetch->isSuccessful(), 'premise: the user\'s own fetch: '.$fetch->getErrorOutput());
        $this->scanAt($opened->copy()->addMinutes(20), $id);

        $this->assertSame(
            $enabled ? [0, 0] : [0, 1],
            $this->storedFigures($id),
            $enabled ? 'with pulling on, a change only a fetch made waits for the hour' : 'with pulling off, it is shared at once'
        );
    }

    // ------------------------------------------------------------------
    // Pull interval
    // ------------------------------------------------------------------

    /** @return array<string, array{0: ?int, 1: int}> saved interval, interval in effect */
    public static function pullIntervals(): array
    {
        return [
            'nothing saved' => [null, 90],
            'saved 120'     => [120, 120],
        ];
    }

    #[Test]
    #[DataProvider('pullIntervals')]
    public function the_next_pull_and_the_shown_interval_follow_the_saved_pull_interval(?int $saved, int $minutes): void
    {
        config(['project-portfolio.pull_interval_minutes' => 90]);
        [$dir, $id] = $this->cloneWithCommitWaiting();
        if ($saved !== null) {
            $this->saveNodeSettings(['pull_interval_minutes' => $saved]);
        }

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $this->pullAfter(121);

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result'], 'premise: pulled');
        $this->assertSame(
            Carbon::parse($pull['pull_started_at'])->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse($pull['pull_next_at'])->toDateTimeString(),
            "the next pull is {$minutes} minutes after this one started"
        );
        $this->assertSame($minutes, $this->shownPull($id)['interval_minutes']);
        $this->assertNotNull($dir);
    }

    #[Test]
    #[DataProvider('pullIntervals')]
    public function a_busy_pull_keeps_the_due_time_its_claim_set_from_the_saved_interval(?int $saved, int $minutes): void
    {
        config(['project-portfolio.pull_interval_minutes' => 90]);
        $r = $this->repos->refusal('index_lock');
        $id = $this->addPullRepo($this->repos, $r['dir']);
        if ($saved !== null) {
            $this->saveNodeSettings(['pull_interval_minutes' => $saved]);
        }

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $this->pullAfter(121);

        $pull = $this->pullColumns($id);
        $this->assertSame('busy', $pull['pull_result'], 'premise: busy, so the claim\'s due time stays');
        $this->assertSame(
            Carbon::parse($pull['pull_started_at'])->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse($pull['pull_next_at'])->toDateTimeString(),
            "the claim set the next pull {$minutes} minutes on"
        );
        $this->assertNoFailedJobs();
    }

    #[Test]
    #[DataProvider('pullIntervals')]
    public function a_lapsed_pull_is_ended_with_the_saved_interval(?int $saved, int $minutes): void
    {
        config(['project-portfolio.pull_interval_minutes' => 90]);
        [, $id] = $this->cloneWithCommitWaiting();
        if ($saved !== null) {
            $this->saveNodeSettings(['pull_interval_minutes' => $saved]);
        }
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();

        // A worker died holding the pull lease: its lease lapsed a second ago.
        $started = Carbon::now('UTC')->subMinutes(5);
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->update([
            'pull_attempt_id' => (string) Str::uuid(),
            'pull_started_at' => $started,
            'pull_until'      => Carbon::now('UTC')->subSecond(),
            'pull_phase'      => 'checking',
        ]);
        $this->pullSweep();

        $pull = $this->pullColumns($id);
        $this->assertSame('pull_failed', $pull['pull_result'], 'premise: the sweep ended the lapsed lease');
        $this->assertSame(
            $started->copy()->addMinutes($minutes)->toDateTimeString(),
            Carbon::parse($pull['pull_next_at'])->toDateTimeString(),
            "the next pull is {$minutes} minutes after the lapsed one started"
        );
    }

    #[Test]
    public function first_pull_times_are_spread_over_the_saved_interval(): void
    {
        config(['project-portfolio.pull_interval_minutes' => 90]);
        $bare = $this->repos->bareRemote();
        $configuredIds = [];
        foreach (['one', 'two', 'three'] as $name) {
            $configuredIds[] = $this->addPullRepo($this->repos, $this->repos->clone($bare, 'configured-'.$name));
        }
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        foreach ($configuredIds as $id) {
            $this->assertSame($this->seededAt($id, 90), $this->pullNextAt($id), 'nothing saved: spread over the configured interval');
        }

        $this->saveNodeSettings(['pull_interval_minutes' => 91]);
        $savedIds = [];
        foreach (['one', 'two', 'three'] as $name) {
            $savedIds[] = $this->addPullRepo($this->repos, $this->repos->clone($bare, 'saved-'.$name));
        }
        $differs = false;
        foreach ($savedIds as $id) {
            $differs = $differs || $this->seededAt($id, 91) !== $this->seededAt($id, 90);
        }
        $this->assertTrue($differs, 'premise: these project ids spread differently over 90 and 91 minutes');

        $this->pullSweep();
        foreach ($savedIds as $id) {
            $this->assertSame($this->seededAt($id, 91), $this->pullNextAt($id), 'spread over the saved interval');
        }
    }

    // ------------------------------------------------------------------
    // Each scalar saved on the screen (PUT settings/node/{setting})
    // ------------------------------------------------------------------

    #[Test]
    public function the_next_check_follows_a_scan_interval_saved_on_the_screen(): void
    {
        config(['project-portfolio.scan_interval_minutes' => 25]);
        $this->allowRoots($this->repos->root());
        $id = $this->addAndCheck($this->dir('project'));
        $this->saveOnTheScreen('scan_interval_minutes', 40);

        $at = $this->start->copy()->addMinutes(26);
        $this->scanAt($at, $id);

        $this->assertSame(
            $at->copy()->addMinutes(40)->toDateTimeString(),
            Carbon::parse($this->locationRow($id)['next_check_at'])->toDateTimeString(),
            'the next check is 40 minutes after this one'
        );
    }

    #[Test]
    public function a_run_takes_a_per_run_limit_saved_on_the_screen(): void
    {
        config(['project-portfolio.describe_per_run_limit' => 4]);
        $this->pendingDescriptions(6);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $this->saveOnTheScreen('requests_per_run', '2');

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertSame(2, (int) $this->lane()['run_budget'], 'the run takes the saved limit');
        $this->assertCount(2, $s->requests());
    }

    #[Test]
    public function the_start_of_a_run_follows_a_daily_limit_saved_on_the_screen(): void
    {
        $this->pendingDescriptions(1);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $this->counted(3, $this->start->copy()->subHour());
        $this->saveOnTheScreen('requests_per_day', 3);

        $this->at(1);
        $this->assertSame('daily_limit', $this->describeAndWork());
        $this->assertCount(0, $s->requests());
    }

    #[Test]
    public function the_pull_sweep_follows_pulling_saved_off_on_the_screen(): void
    {
        [, $id] = $this->cloneWithCommitWaiting();
        config(['project-portfolio.pull_enabled' => true]);
        $this->saveOnTheScreen('pull_enabled', false);

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->pullSweep();

        $this->assertSame(0, $this->queuedPullJobs(), 'nothing is queued');
        $this->assertSame('off_node', $this->shownPull($id)['state']);
        $this->assertFalse($this->shownPull($id)['node_enabled']);
    }

    #[Test]
    public function the_next_pull_follows_a_pull_interval_saved_on_the_screen(): void
    {
        config(['project-portfolio.pull_interval_minutes' => 90]);
        [, $id] = $this->cloneWithCommitWaiting();
        $this->saveOnTheScreen('pull_interval_minutes', 120);

        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $this->pullAfter(121);

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result'], 'premise: pulled');
        $this->assertSame(
            Carbon::parse($pull['pull_started_at'])->addMinutes(120)->toDateTimeString(),
            Carbon::parse($pull['pull_next_at'])->toDateTimeString(),
            'the next pull is 120 minutes after this one started'
        );
        $this->assertSame(120, $this->shownPull($id)['interval_minutes']);
    }

    // ------------------------------------------------------------------

    /** A directory under the run root (created with its parents). */

    /** PUT settings/node/{setting} as a signed-in user; it must be saved. */
    private function saveOnTheScreen(string $setting, mixed $value): void
    {
        $response = $this->actingAs($this->makeUser())->putJson($this->api('/settings/node/'.$setting), ['value' => $value]);
        $response->assertStatus(200);
        $this->assertSame('settings', $response->json($setting.'.source'), "{$setting} is saved");
    }
    private function dir(string $name): string
    {
        $path = $this->repos->root().'/'.$name;
        if (! is_dir($path)) {
            mkdir($path, 0700, true);
        }

        return $path;
    }

    private function postProject(string $path, User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson($this->api('/projects'), ['path' => $path]);
    }

    private function moveProject(string $id, string $path, User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $path]);
    }

    /** Move the clock a minute past $id's next check and run one scan sweep. */
    private function dueScan(string $id): void
    {
        $next = Carbon::parse((string) $this->locationRow($id)['next_check_at'], 'UTC');
        Carbon::setTestNow($next->addMinute());
        $this->runScan();
        $this->assertSame(
            Carbon::now('UTC')->toDateTimeString(),
            Carbon::parse((string) $this->locationRow($id)['last_checked_at'])->toDateTimeString(),
            'premise: the sweep checked the project'
        );
    }

    /**
     * $count checked plain projects with a README carrying a unique marker,
     * added one second apart from $from (default: the start). Returns their
     * ids in the order added.
     *
     * @return list<string>
     */
    private function pendingDescriptions(int $count, ?Carbon $from = null): array
    {
        $from ??= $this->start;
        $this->allowRoots($this->repos->root());
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            Carbon::setTestNow($from->copy()->addSeconds($i));
            $dir = $this->dir('pending-'.Str::lower(Str::random(10)));
            file_put_contents($dir.'/README.md', 'Marker '.Str::random(12).".\n");
            $id = $this->addAndCheck($dir);
            $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: the check found material');
            $ids[] = $id;
        }
        Carbon::setTestNow($from->copy()->addSeconds($count));

        return $ids;
    }

    /** Half a minute into minute $minutes after the start, as a sweep would run. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->start->copy()->addMinutes($minutes)->addSeconds(30));
    }

    /** $count ledger rows this node counted at $at, for projects no longer here. */
    private function counted(int $count, Carbon $at): void
    {
        for ($i = 0; $i < $count; $i++) {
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

    private function analysisSettings(User $user): array
    {
        $response = $this->actingAs($user)->getJson($this->api('/settings/analysis-model'));
        $response->assertStatus(200);

        return $response->json();
    }

    /** The node switch: configured as $configured, saved as $saved (null: nothing saved). */
    private function setSwitch(bool $configured, ?bool $saved): void
    {
        config(['project-portfolio.pull_enabled' => $configured]);
        if ($saved !== null) {
            $this->saveNodeSettings(['pull_enabled' => $saved]);
        }
    }

    /**
     * A clone with one pushed commit waiting, added and checked. Returns
     * the directory and the project id.
     *
     * @return array{0: string, 1: string}
     */
    private function cloneWithCommitWaiting(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->pushCommits($this->repos->pusher($bare), 1);

        return [$dir, $this->addPullRepo($this->repos, $dir)];
    }

    /**
     * An uncommitted file, seen by a scan 20 minutes on: a coalescible
     * change shared at once, which opens the hour. Returns its time.
     */
    private function openTheHour(string $dir, string $id): Carbon
    {
        $at = Carbon::now('UTC')->addMinutes(20)->startOfSecond();
        file_put_contents($dir.'/work.txt', 'work');
        touch($dir.'/work.txt', $at->getTimestamp());
        $this->scanAt($at, $id);
        $this->assertNotNull($this->locationRow($id)['coalesced_publish_at'], 'premise: the hour is open');

        return $at;
    }

    /** [git_ahead, git_behind] of the project record as stored (the shared facts). */
    private function storedFigures(string $id): array
    {
        $row = $this->projectRow($id);

        return [
            $row['git_ahead'] === null ? null : (int) $row['git_ahead'],
            $row['git_behind'] === null ? null : (int) $row['git_behind'],
        ];
    }

    /** The first pull time the sweep gives $id now, spread over $minutes by its id. */
    private function seededAt(string $id, int $minutes): string
    {
        return Carbon::now('UTC')->addSeconds(crc32($id) % ($minutes * 60))->toDateTimeString();
    }

    private function pullNextAt(string $id): string
    {
        $next = $this->pullColumns($id)['pull_next_at'];
        $this->assertNotNull($next, 'the first pull time is set');

        return Carbon::parse($next)->toDateTimeString();
    }
}
