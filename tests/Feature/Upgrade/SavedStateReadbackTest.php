<?php

namespace Tests\Feature\Upgrade;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Jobs\PullProjectJob;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\PullJourney;
use Tests\Support\SavedStateJourney;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeRepositories;
use Tests\TestCase;

/**
 * Rows the Laravel 11 line stored (tests/Fixtures/upgrade/saved-state.json)
 * carry on exactly as rows stored now do.
 *
 * The same state is made twice in one test, then carried on the same way:
 *
 * 1. natively: built through the package's own paths (SavedStateJourney,
 *    the steps the fixture was captured with), ending at the capture
 *    instant;
 * 2. from the fixture: the rows inserted raw in their recorded order, the
 *    directories rebuilt from the recorded recipe at the recorded root, the
 *    capture's configuration and application key. The stand-in model
 *    server the rows name is pointed at this test's own stand-in (its
 *    stored address held the capture's port).
 *
 * Each is then read and carried on with the clock frozen: the node
 * settings and model tests read over HTTP, then at the capture instant one
 * `project-portfolio:scan`, one `:pull` and one `:describe` sweep (jobs
 * through the database queue, `queue:work --once`), a new model test, and
 * 31 minutes later, past the back-offs, one more scan and pull. What each
 * step did (which locations were checked and pulled, the rows and notes
 * left, the lane, the ledger, the model requests made, the answers) is
 * compared between the two, values drawn at random by presence only.
 *
 * Then the outcomes are checked against the state itself: each due
 * location is checked once, the expired claim taken, the failing and
 * unreachable ones wait out their back-offs and are worked after, the
 * paused one is left, the lost queued pull is queued again once, the
 * interrupted pull gets its check-only attempt, the expired lane token is
 * replaced, the daily count counts only the ledger rows inside the day,
 * the description due and every owed note are each asked for once, the
 * abandoned model test is shown abandoned and a new one runs, and the
 * node settings resolve to the saved values.
 */
class SavedStateReadbackTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use NoteJourney;
    use SavedStateJourney;

    private const FIXTURE = 'saved-state.json';

    /** Minutes after the capture instant the second scan and pull run: past every back-off in the state. */
    private const AFTER_BACKOFFS_MINUTES = 31;

    /** Location columns holding a value drawn at random: compared by presence. */
    private const DRAWN_LOCATION_COLUMNS = ['claim_token', 'pull_queued_token', 'pull_attempt_id', 'describe_attempt_id', 'note_attempt_id'];

    /** Lane columns holding a value drawn at random: compared by presence. */
    private const DRAWN_LANE_COLUMNS = ['run_id', 'queued_token', 'attempt_id', 'attempt_project_id'];

    private ?string $root = null;

    /** @var list<string> */
    private array $controls = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function tearDown(): void
    {
        try {
            $this->stopStandIns();
            Carbon::setTestNow();
            foreach ($this->controls as $control) {
                @unlink($control);
            }
            if ($this->root !== null) {
                UpgradeRepositories::remove($this->root);
                @rmdir(dirname($this->root));
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function rows_stored_on_laravel_11_carry_on_as_rows_stored_now(): void
    {
        $fixture = UpgradeFixtures::load(self::FIXTURE);
        $capture = Carbon::parse($fixture['now'], 'UTC');
        $this->assertSame(UpgradeFixtures::CAPTURE_INSTANT, $fixture['now'], 'premise: the state was captured at the capture instant');
        $this->assertSame(self::NODE_A, $fixture['node_id'], 'premise: the state is node A\'s');
        $this->assertSame([], $fixture['hand_set'], 'premise: no stored value was set by hand');
        $this->root = $fixture['directory_root'];

        // 1. The state built now, through the package's paths.
        $built = $this->buildSavedState($this->root, $this->controls);
        $this->assertEquals($capture, Carbon::now('UTC'), 'premise: the native state ends at the capture instant');
        $config = $built['config'];
        ksort($config);
        $this->assertSame($fixture['config'], $config, 'premise: the native state has the recorded configuration');
        $this->assertSame($fixture['directories'], $built['recipe'], 'premise: the native state has the recorded directories');
        $this->assertEqualsCanonicalizing(array_keys($fixture['states']['projects']), array_keys($built['ids']), 'premise: the same projects');
        $native = $this->carryOn($capture, $built['ids'], $built['owner'], $built['abandoned'], $built['succeeded'], $built['standIn']);

        $this->stopStandIns();
        UpgradeRepositories::remove($this->root);
        $this->emptyEveryTable();

        // 2. The rows Laravel 11 stored.
        UpgradeRepositories::build($this->root, $fixture['directories']);
        config($fixture['config']);
        Carbon::setTestNow($capture);
        foreach ($fixture['tables'] as $entry) {
            foreach ($entry['rows'] as $row) {
                DB::table($entry['table'])->insert($row);
            }
            $this->assertSame(count($entry['rows']), DB::table($entry['table'])->count(), "premise: {$entry['table']} holds the stored rows");
        }
        $standIn = $this->standIn();
        $this->assertSame(1, DB::table('llm_servers')->where('id', $fixture['states']['model_server_id'])->update(['server_url' => $standIn->url()]), 'premise: the stored server is pointed at this test\'s stand-in');
        $states = $fixture['states'];
        $saved = $this->carryOn(
            $capture,
            $states['projects'],
            User::query()->findOrFail($states['owner']),
            User::query()->findOrFail($states['model_tests']['abandoned']),
            User::query()->findOrFail($states['model_tests']['succeeded']),
            $standIn,
        );

        // The same outcomes, step by step.
        $this->assertSame(array_keys($native), array_keys($saved), 'premise: the same steps');
        foreach ($native as $step => $outcome) {
            $this->assertSame($outcome, $saved[$step], "stored on Laravel 11 or now, the state gives the same outcome at: {$step}");
        }

        // What those outcomes are, read from the stored state.
        $this->assertOutcomesFollowTheState($fixture, $saved);
    }

    /**
     * Reads the state and carries it on (see the class comment). Returns what
     * each step did, keyed by step, with project ids replaced by the
     * projects' names and values drawn at random by their presence.
     *
     * @param array<string, string> $ids project ids by name
     * @return array<string, mixed>
     */
    private function carryOn(Carbon $capture, array $ids, User $owner, User $abandoned, User $succeeded, ModelStandIn $standIn): array
    {
        $names = array_flip($ids);
        $start = $this->locationsByName($names);
        $startLane = $this->lane();
        $requests = count($standIn->requests());
        $notes = count(self::noteRequests($standIn));
        $out = [];

        // Read.
        $out['the daily count'] = DescriptionRequest::countedInLastDay(self::NODE_A, Carbon::now('UTC'));
        $out['node settings'] = $this->actingAs($owner)->getJson($this->api('/settings/node'))->assertStatus(200)->json();
        $this->asNode(self::NODE_B);
        $out['node B settings'] = $this->actingAs($owner)->getJson($this->api('/settings/node'))->assertStatus(200)->json();
        $this->asNode(self::NODE_A);
        $out['model tests shown'] = [
            'abandoned' => self::shownTest($this->actingAs($abandoned)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200)->json()),
            'succeeded' => self::shownTest($this->actingAs($succeeded)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200)->json()),
        ];

        // At the capture instant: one scan, one pull and one describe sweep.
        $this->assertEquals($capture, Carbon::now('UTC'), 'premise: carried on from the capture instant');
        $this->assertSame(0, Artisan::call('project-portfolio:scan'), 'the scan sweep exits 0');
        $out['scan at the capture instant'] = ['output' => trim(Artisan::output()), 'checked' => $this->checkedSince($start, $names)];

        $out['pull at the capture instant'] = ['output' => $this->pullSweep(), 'queued' => $this->queuedPulls($names)];
        $out['pull at the capture instant']['jobs worked'] = $this->workUntilEmpty();
        // The projects with no pull time before that the sweep did not pull:
        // their first pull time was seeded from their ids.
        $seeded = array_values(array_diff(
            array_keys(array_filter($start, static fn (array $row): bool => $row['pull_next_at'] === null)),
            $out['pull at the capture instant']['queued'],
        ));

        $ledger = DB::table('project_portfolio_description_requests')->pluck('id')->all();
        $out['describe at the capture instant'] = ['output' => $this->describe(), 'jobs worked' => $this->workUntilEmpty()];
        $out['describe at the capture instant']['ledger rows added'] = $this->ledgerRowsSince($ledger, $names);
        $out['describe at the capture instant']['model requests'] = count($standIn->requests()) - $requests;
        $out['describe at the capture instant']['change-note requests'] = count(self::noteRequests($standIn)) - $notes;
        $lane = $this->lane();
        $out['lane after the describe sweep'] = self::presenceOf($lane, self::DRAWN_LANE_COLUMNS) + [
            'queued token replaced' => $lane['queued_token'] !== $startLane['queued_token'],
            'run replaced'          => $lane['run_id'] !== $startLane['run_id'],
        ];
        $out['rows at the capture instant'] = $this->rowsByName($names, $seeded, $owner);
        $out['change notes'] = $this->changeNotesByName($names);

        // A new model test of the one shown abandoned.
        $test = $this->actingAs($abandoned)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) DB::table('project_portfolio_settings')->where('node_id', self::NODE_A)->value('server_id'),
            'model'     => (string) DB::table('project_portfolio_settings')->where('node_id', self::NODE_A)->value('model'),
        ]);
        $out['new model test'] = ['status' => $test->getStatusCode(), 'jobs worked' => $this->workUntilEmpty()];
        $out['new model test']['shown'] = self::shownTest($this->actingAs($abandoned)->getJson($this->api('/settings/analysis-model/test'))->assertStatus(200)->json());

        // Past the back-offs: one more scan and pull.
        $after = $this->locationsByName($names);
        Carbon::setTestNow($capture->copy()->addMinutes(self::AFTER_BACKOFFS_MINUTES));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'), 'the scan sweep exits 0');
        $out['scan after the back-offs'] = ['checked' => $this->checkedSince($after, $names)];
        // The seeded projects' first pull times come from their ids, which
        // differ between the two states and between runs; under the default
        // in-flight cap the ones that come due first could take every slot
        // before the unreachable one's time. Room for every location here
        // keeps what this sweep queues independent of the ids.
        $locations = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->count();
        config(['project-portfolio.pull_in_flight' => $locations + 1]);
        $this->pullSweep();
        $queuedAfter = $this->queuedPulls($names);
        $this->assertLessThan(PullSettings::inFlight(), count($queuedAfter), 'premise: the in-flight cap is not what decides this sweep');
        $this->assertLessThan(PullSettings::perRun(), count($queuedAfter), 'premise: the per-run cap is not what decides this sweep');
        $out['pull after the back-offs'] = ['queued' => array_values(array_diff($queuedAfter, $seeded))];
        $this->workUntilEmpty();
        $out['rows after the back-offs'] = $this->rowsByName($names, $seeded, $owner, maskSeededPulls: true);

        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is left on the queue');

        return $out;
    }

    /** Checks the saved state's outcomes against what the stored rows say is due. */
    private function assertOutcomesFollowTheState(array $fixture, array $saved): void
    {
        $tables = array_column($fixture['tables'], 'rows', 'table');
        $names = array_flip($fixture['states']['projects']);
        $capture = Carbon::parse($fixture['now'], 'UTC');
        $location = [];
        foreach ($tables['project_portfolio_locations'] as $row) {
            $location[$names[$row['project_id']]] = $row;
        }
        $paused = [];
        foreach ($tables['project_portfolio_projects'] as $row) {
            if ((int) $row['paused'] === 1) {
                $paused[] = $names[$row['id']];
            }
        }

        // Scan: every location due at the capture instant and not paused is
        // checked once, the expired claim taken; the failing one waits out
        // its back-off and is checked after; the paused one is left.
        $due = array_keys(array_filter($location, static fn (array $row): bool => Carbon::parse($row['next_check_at'], 'UTC')->lte($capture)));
        $dueNotPaused = array_values(array_diff($due, $paused));
        sort($dueNotPaused);
        $this->assertSame(['scan-paused'], $paused, 'premise: one project is paused');
        $this->assertContains('scan-paused', $due, 'premise: the paused one is due by its time');
        $this->assertContains('scan-claimed', $due, 'premise: the claimed one is due by its time');
        $this->assertTrue(Carbon::parse($location['scan-claimed']['claimed_until'], 'UTC')->lt($capture), 'premise: its claim has expired');
        $this->assertNotContains('scan-failing', $due, 'premise: the failing one is in its back-off');
        $this->assertSame($dueNotPaused, $saved['scan at the capture instant']['checked'], 'each due location is checked, the expired claim taken, the paused one left');
        $rows = $saved['rows at the capture instant'];
        foreach ($dueNotPaused as $name) {
            $this->assertSame($capture->format('Y-m-d H:i:s'), $rows[$name]['location']['last_checked_at'], "{$name} is checked once, at the capture instant");
            $this->assertFalse($rows[$name]['location']['claim_token'], "{$name}'s claim is released");
        }
        $this->assertSame($location['scan-paused']['last_checked_at'], $rows['scan-paused']['location']['last_checked_at'], 'the paused one is not checked');
        $this->assertSame($location['scan-failing']['last_checked_at'], $rows['scan-failing']['location']['last_checked_at'], 'the failing one is not checked in its back-off');
        $this->assertContains('scan-failing', $saved['scan after the back-offs']['checked'], 'the failing one is checked after its back-off');
        $this->assertNotContains('scan-paused', $saved['scan after the back-offs']['checked'], 'the paused one is still left');

        // Pull: the due one and the lost queued one are queued (the lost one
        // once); the unreachable and interrupted ones wait for their times
        // and are pulled after.
        $this->assertTrue(Carbon::parse($location['pull-due']['pull_next_at'], 'UTC')->lte($capture), 'premise: one pull is due');
        $this->assertNotNull($location['pull-lost']['pull_queued_token'], 'premise: one pull was queued');
        $this->assertTrue(Carbon::parse($location['pull-lost']['pull_queued_at'], 'UTC')->lt($capture->copy()->subSeconds((int) config('project-portfolio.pull_queued_pending_seconds'))), 'premise: its job was not taken within the pending bound');
        $this->assertSame('unreachable', $location['pull-unreachable']['pull_result'], 'premise: one remote cannot be reached');
        $this->assertTrue(Carbon::parse($location['pull-unreachable']['pull_next_at'], 'UTC')->gt($capture), 'premise: it is in its back-off');
        $this->assertSame('interrupted', $location['pull-interrupted']['pull_result'], 'premise: one update was interrupted');
        $this->assertNotNull($location['pull-interrupted']['pull_update_from'], 'premise: its from is kept');
        $this->assertNotNull($location['pull-interrupted']['pull_update_to'], 'premise: its to is kept');
        $this->assertSame(['pull-due', 'pull-lost'], $saved['pull at the capture instant']['queued'], 'the due pull and the lost queued pull are queued, each once');
        $this->assertFalse($rows['pull-lost']['location']['pull_queued_token'], 'the lost pull\'s token is used');
        $this->assertNotNull($rows['pull-lost']['location']['pull_result'], 'the lost pull ran');
        $this->assertSame($location['pull-unreachable']['pull_result'], $rows['pull-unreachable']['location']['pull_result'], 'the unreachable one is not pulled in its back-off');
        $this->assertSame($location['pull-unreachable']['pull_failures'], $rows['pull-unreachable']['location']['pull_failures'], 'the unreachable one\'s failures are as stored');
        $this->assertSame('interrupted', $rows['pull-interrupted']['location']['pull_result'], 'the interrupted one waits for its time');
        $this->assertSame(['pull-interrupted', 'pull-unreachable'], $saved['pull after the back-offs']['queued'], 'after their times the interrupted and unreachable ones are pulled');
        $after = $saved['rows after the back-offs'];
        $this->assertSame($location['pull-interrupted']['pull_update_from'], $after['pull-interrupted']['location']['pull_update_from'], 'the interrupted pull\'s from is kept through its check-only attempt');
        $this->assertSame((int) $location['pull-unreachable']['pull_failures'] + 1, (int) $after['pull-unreachable']['location']['pull_failures'], 'the unreachable one fails once more');
        $this->assertSame('interrupted', $after['pull-interrupted']['location']['pull_result'], 'the check-only attempt finds the repository still inconsistent (git\'s index lock is held), so the mark stays');
        $this->assertSame($location['pull-interrupted']['pull_update_to'], $after['pull-interrupted']['location']['pull_update_to'], 'the interrupted pull\'s to is kept through its check-only attempt');
        $this->assertSame(
            $capture->copy()->addMinutes(self::AFTER_BACKOFFS_MINUTES + 60)->format('Y-m-d H:i:s'),
            $after['pull-interrupted']['location']['pull_next_at'],
            'the check-only attempt ran: the next one is an interval later',
        );

        // Describe: the expired lane token is replaced and the daily count is
        // the ledger rows inside the day.
        $lane = $tables['project_portfolio_describe_lanes'][0];
        $this->assertTrue(Carbon::parse($lane['queued_at'], 'UTC')->lt($capture), 'premise: the lane holds a queued token from before');
        $this->assertTrue(Carbon::parse($lane['backoff_until'], 'UTC')->lt($capture), 'premise: the lane\'s back-off has ended');
        $this->assertTrue($saved['lane after the describe sweep']['queued token replaced'], 'the expired lane token is replaced');
        $this->assertSame('queued', $saved['describe at the capture instant']['output'], 'the describe sweep queues a run');
        $ledger = $tables['project_portfolio_description_requests'];
        $inside = count(array_filter($ledger, static fn (array $row): bool => Carbon::parse($row['counted_at'], 'UTC')->gt($capture->copy()->subDay())));
        $this->assertSame(count($ledger) - 1, $inside, 'premise: one ledger row is outside the day');
        $this->assertSame($inside, $saved['the daily count'], 'the daily count counts only the ledger rows inside the day');
        // A description is asked for exactly where the stored rows say one
        // is due (a described project whose material is no longer the one it
        // was described from), and every note owed in the stored rows is
        // asked for once; each request is written.
        $descriptionDue = [];
        foreach ($tables['project_portfolio_projects'] as $project) {
            $name = $names[$project['id']];
            if ($project['description_fingerprint'] !== null && $project['description_fingerprint'] !== $location[$name]['material_fingerprint']) {
                $descriptionDue[] = $name;
            }
        }
        sort($descriptionDue);
        $this->assertSame(['description-due'], $descriptionDue, 'premise: one stored project is due for a description');
        $owed = array_keys(array_filter($location, static fn (array $row): bool => $row['note_owed_since'] !== null));
        sort($owed);
        $this->assertSame(['description-due', 'early', 'note-due'], $owed, 'premise: three projects are owed a note');
        $added = $saved['describe at the capture instant']['ledger rows added'];
        $described = array_values(array_map(static fn (array $r): string => $r[0], array_filter($added, static fn (array $r): bool => $r[1] === 'description')));
        $this->assertSame($descriptionDue, $described, 'a description is asked for exactly where one is due, once');
        foreach ($descriptionDue as $name) {
            $this->assertSame($capture->format('Y-m-d H:i:s'), $rows[$name]['project']['description_at'], "{$name}'s new description is written");
            $this->assertSame($rows[$name]['location']['material_fingerprint'], $rows[$name]['project']['description_fingerprint'], "{$name}'s description is now current");
        }
        foreach ($owed as $name) {
            $this->assertCount(1, array_filter($added, static fn (array $r): bool => $r[0] === $name && $r[1] === 'note'), "the note owed for {$name} is asked for once");
            $this->assertCount(1, $saved['change notes'][$name] ?? [], "the note owed for {$name} is written");
        }
        $this->assertSame('pulled', $location['pull-due']['pull_result'], 'premise: pull-due was pulled before the capture and not checked since');
        // Its next pull time is one 60-minute interval after the pull.
        $this->assertTrue(Carbon::parse($location['pull-due']['last_checked_at'], 'UTC')->lt(Carbon::parse($location['pull-due']['pull_next_at'], 'UTC')->subMinutes(60)), 'premise: its last check predates the pull');
        $this->assertCount(1, array_filter($added, static fn (array $r): bool => $r[0] === 'pull-due' && $r[1] === 'note'), 'the commit pulled before the capture is noted once after the check at the capture instant');
        $notes = count(array_filter($added, static fn (array $r): bool => $r[1] === 'note'));
        $this->assertSame(count($added), $saved['describe at the capture instant']['model requests'], 'one model request per ledger row');
        $this->assertSame($notes, $saved['describe at the capture instant']['change-note requests'], 'one change-note request per note row');
        $this->assertSame(count($descriptionDue) + $notes, count($added), 'nothing else is asked for');

        // Model tests and node settings.
        $this->assertSame('abandoned', $saved['model tests shown']['abandoned']['state'], 'the model test queued past its bound is shown abandoned');
        $this->assertSame('succeeded', $saved['model tests shown']['succeeded']['state'], 'the succeeded model test is shown succeeded');
        $this->assertSame(202, $saved['new model test']['status'], 'a new test is allowed');
        $this->assertSame('succeeded', $saved['new model test']['shown']['state'], 'the new test runs');
        $settings = $tables['project_portfolio_node_settings'];
        $this->assertSame(
            json_decode($settings[0]['allowed_locations'], true),
            array_column($saved['node settings']['allowed_locations']['locations'], 'path'),
            'the allowed locations are the saved list',
        );
        $this->assertSame('settings', $saved['node settings']['allowed_locations']['source']);
        foreach (['scan_interval_minutes', 'pull_interval_minutes', 'requests_per_run', 'requests_per_day', 'pull_enabled'] as $setting) {
            $value = $settings[0][$setting];
            $this->assertSame(['value' => $setting === 'pull_enabled' ? (bool) $value : $value, 'source' => 'settings'], array_intersect_key($saved['node settings'][$setting], ['value' => 1, 'source' => 1]), "{$setting} resolves to the saved value");
        }
        $this->assertSame('[]', $settings[1]['allowed_locations'], 'premise: node B\'s list is saved empty');
        $this->assertSame(['source' => 'settings', 'locations' => []], array_intersect_key($saved['node B settings']['allowed_locations'], ['source' => 1, 'locations' => 1]), 'node B\'s saved empty list resolves as empty');
    }

    /** @return array<string, array<string, mixed>> this node's location rows by project name */
    private function locationsByName(array $names): array
    {
        $rows = [];
        foreach (DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->get() as $row) {
            $rows[$names[$row->project_id]] = (array) $row;
        }
        ksort($rows);

        return $rows;
    }

    /** @return list<string> the projects whose last check is newer than in $before, sorted */
    private function checkedSince(array $before, array $names): array
    {
        $checked = [];
        foreach ($this->locationsByName($names) as $name => $row) {
            if ($row['last_checked_at'] !== ($before[$name]['last_checked_at'] ?? null)) {
                $checked[] = $name;
            }
        }
        sort($checked);

        return $checked;
    }

    /** @return list<string> the projects of the pull jobs waiting on the queue, sorted */
    private function queuedPulls(array $names): array
    {
        $queued = [];
        foreach ($this->queuedJobPayloads() as $payload) {
            $job = unserialize($payload['data']['command']);
            $this->assertInstanceOf(PullProjectJob::class, $job, 'only pull jobs wait after a pull sweep');
            $queued[] = $names[$job->projectId];
        }
        sort($queued);

        return $queued;
    }

    /** @return list<array{0: string, 1: string, 2: string}> (project, work, counted_at) of the ledger rows not in $before, sorted */
    private function ledgerRowsSince(array $before, array $names): array
    {
        $added = [];
        foreach (DB::table('project_portfolio_description_requests')->whereNotIn('id', $before)->get() as $row) {
            $added[] = [$names[$row->project_id], (string) $row->work, (string) $row->counted_at];
        }
        sort($added);

        return $added;
    }

    /**
     * Every project's record and this node's location row, by name: ids
     * replaced by names, random values by their presence. A project whose
     * first pull time the pull sweep seeded (from its id) has that time
     * checked to lie within one interval and then compared by presence; with
     * $maskSeededPulls, all its pull columns are (a seeded pull may have
     * come due).
     *
     * @param list<string> $seeded
     * @return array<string, array{project: array<string, mixed>, location: array<string, mixed>}>
     */
    private function rowsByName(array $names, array $seeded, User $owner, bool $maskSeededPulls = false): array
    {
        $rows = [];
        $span = (int) DB::table('project_portfolio_node_settings')->where('node_id', self::NODE_A)->value('pull_interval_minutes') * 60;
        foreach ($this->locationsByName($names) as $name => $location) {
            unset($location['project_id']);
            $location = self::presenceOf($location, self::DRAWN_LOCATION_COLUMNS);
            if (in_array($name, $seeded, true)) {
                if ($maskSeededPulls) {
                    foreach (array_keys($location) as $column) {
                        if (str_starts_with($column, 'pull_')) {
                            $location[$column] = '(a seeded pull)';
                        }
                    }
                } else {
                    $this->assertNotNull($location['pull_next_at'], "{$name}'s first pull time is seeded");
                    $offset = Carbon::parse($location['pull_next_at'], 'UTC')->getTimestamp() - Carbon::now('UTC')->getTimestamp();
                    $this->assertTrue($offset >= 0 && $offset < $span, "{$name}'s first pull time lies within one interval ({$offset} s)");
                    $location['pull_next_at'] = '(seeded within the interval)';
                }
            }
            $project = (array) DB::table('project_portfolio_projects')->where('id', array_search($name, $names, true))->first();
            unset($project['id']);
            $this->assertSame((string) $owner->id, $project['user_id'], "{$name} is the owner's");
            $project['user_id'] = '(the owner)';
            $rows[$name] = ['project' => $project, 'location' => $location];
        }

        return $rows;
    }

    /** @return array<string, list<array<string, mixed>>> each project's change notes, oldest first, without their ids */
    private function changeNotesByName(array $names): array
    {
        $notes = [];
        foreach (DB::table('project_portfolio_change_notes')->orderBy('written_at')->orderBy('text')->get() as $note) {
            $note = (array) $note;
            $name = $names[$note['project_id']];
            unset($note['id'], $note['project_id'], $note['user_id']);
            $notes[$name][] = $note;
        }
        ksort($notes);

        return $notes;
    }

    /** A model test as shown, without its ids. */
    private static function shownTest(?array $shown): ?array
    {
        if ($shown === null) {
            return null;
        }
        unset($shown['id'], $shown['server_id']);

        return $shown;
    }

    /** $row with each of $columns replaced by whether it holds a value. */
    private static function presenceOf(array $row, array $columns): array
    {
        foreach ($columns as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = $row[$column] !== null;
            }
        }

        return $row;
    }

    /** Deletes every row of every table, so the second state starts from nothing. */
    private function emptyEveryTable(): void
    {
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
            DB::table($table->name)->delete();
        }
        $this->app->forgetScopedInstances();
    }
}
