<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Models\Server;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * Every reader of "summary pending" agrees with the run. Each project's
 * state is reached through the real paths (add, check, scan, pause, move
 * and the describe run itself, with a stand-in model), then read back
 * through `GET /projects`, `GET /projects/{id}` and the action answers,
 * and the projects the next run actually asks about are compared with the
 * ones shown pending and eligible.
 *
 * Held here, pending means "needs a description" (not paused, not
 * missing, checked, something to describe, not described from the current
 * material), and the reason is the first that applies: assistant
 * unavailable, no model, server gone, limits zero, in progress, last
 * failed, server back-off, once a day, daily limit, waiting. Not held here,
 * pending means no description and neither paused nor missing, with no
 * reason.
 */
class PendingReadersTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private const UNUSABLE = "The model server's answer could not be used.";

    private ProjectFixtures $fixtures;

    private User $owner;

    /** @var array<string, string> project name => directory */
    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->owner = $this->makeUser();
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function the_projects_shown_pending_and_eligible_are_the_ones_the_run_asks_about(): void
    {
        $sa = $this->standIn();
        $serverA = $sa->register('SA', ['model-one']);
        $sa->script(
            ModelStandIn::ok(), ModelStandIn::ok(),   // O and E at t0
            ModelStandIn::ok(),                       // R at t0 + 24 h 30 min
            ModelStandIn::empty(),                    // F2 fails
            ModelStandIn::empty(),                    // F1 fails
            ModelStandIn::ok('Described at last.'),   // the run under test
        );
        $sb = $this->standIn();
        $serverB = $sb->register('SB', ['model-b']);
        $sb->answer(ModelStandIn::ok('Described on B.'));
        $this->chooseModel($serverA, 'model-one');
        $this->asNode(self::NODE_B);
        $this->chooseModel($serverB, 'model-b');
        $this->asNode(self::NODE_A);

        $t0 = Carbon::now('UTC')->addMinute()->startOfSecond();
        $ids = [];

        // t0: O and E described on A; HBd described on B.
        Carbon::setTestNow($t0);
        $ids['O'] = $this->project('O');
        $ids['E'] = $this->project('E');
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(2, $sa->requests(), 'premise: O and E described');
        $this->asNode(self::NODE_B);
        $ids['HBd'] = $this->project('HBd');
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $sb->requests(), 'premise: HBd described on B');
        $this->asNode(self::NODE_A);

        // t0 + 24 h 30 min: R described.
        Carbon::setTestNow($t0->copy()->addHours(24)->addMinutes(30));
        $ids['R'] = $this->project('R');
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(3, $sa->requests(), 'premise: R described');

        // t0 + 24 h 31 min: F2's answer is unusable.
        Carbon::setTestNow($t0->copy()->addHours(24)->addMinutes(31));
        $ids['F2'] = $this->project('F2');
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(4, $sa->requests(), 'premise: F2 asked');
        $this->assertSame(self::UNUSABLE, $this->locationRow($ids['F2'])['describe_reason'], 'premise: F2 failed');

        // t0 + 25 h: O's and R's READMEs change and the scan sees it (F2 is checked after its failure).
        file_put_contents($this->dirs['O'].'/README.md', "Marker-O. Rewritten.\n");
        file_put_contents($this->dirs['R'].'/README.md', "Marker-R. Rewritten.\n");
        $this->scanAt($t0->copy()->addHours(25), $ids['O'], $ids['R'], $ids['F2']);
        $this->settleNoteStartingPoints();

        // Paused, about to go missing, never successfully checked, empty.
        $ids['P'] = $this->project('P');
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$ids['P'].'/pause'))->assertStatus(200);
        $ids['M'] = $this->project('M');
        $ids['C'] = $this->relocatedBeforeItsFirstCheck('C');
        $ids['X'] = $this->addAndCheck($this->fixtures->plainDir('X'), $this->owner);
        $this->assertNull($this->locationRow($ids['X'])['material_fingerprint'], 'premise: X has nothing to describe');

        // Held by B: never described, paused there, about to go missing there.
        $this->asNode(self::NODE_B);
        $ids['HBn'] = $this->project('HBn');
        $ids['HBp'] = $this->project('HBp');
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$ids['HBp'].'/pause'))->assertStatus(200);
        $ids['HBm'] = $this->project('HBm');
        $this->asNode(self::NODE_A);
        rename($this->dirs['M'], $this->dirs['M'].'-gone');
        rename($this->dirs['HBm'], $this->dirs['HBm'].'-gone');

        // t0 + 25 h 20 min: each node's scan marks its project missing.
        $missingAt = $t0->copy()->addHours(25)->addMinutes(20);
        $this->scanAt($missingAt, $ids['M']);
        $this->asNode(self::NODE_B);
        $this->runScan();
        $this->asNode(self::NODE_A);
        $this->assertTrue((bool) $this->projectRow($ids['M'])['missing'], 'premise: M is missing');
        $this->assertTrue((bool) $this->projectRow($ids['HBm'])['missing'], 'premise: HBm is missing');

        // t0 + 25 h 21 min: F1's answer is unusable (a run of one, so nothing else is asked).
        Carbon::setTestNow($t0->copy()->addHours(25)->addMinutes(21));
        $ids['F1'] = $this->project('F1');
        $perRun = config('project-portfolio.describe_per_run_limit');
        config(['project-portfolio.describe_per_run_limit' => 1]);
        $this->assertSame('queued', $this->describeAndWork());
        config(['project-portfolio.describe_per_run_limit' => $perRun]);
        $this->assertCount(5, $sa->requests(), 'premise: F1 asked');
        $this->assertSame(self::UNUSABLE, $this->locationRow($ids['F1'])['describe_reason'], 'premise: F1 failed');

        // V: added here, then moved to B after A's last sweep, so A keeps its
        // leftover row (its next sweep would drop it).
        $ids['V'] = $this->project('V');
        $this->asNode(self::NODE_B);
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$ids['V'].'/move'), ['path' => $this->dir('VonB')])->assertStatus(202);
        $this->workQueueOnce();
        $this->asNode(self::NODE_A);
        $this->assertNotNull($this->locationRow($ids['V'], allowEmpty: true), 'premise: A still has V\'s leftover row');

        // t0 + 25 h 22 min: N, never described.
        Carbon::setTestNow($t0->copy()->addHours(25)->addMinutes(22));
        $ids['N'] = $this->project('N');

        Carbon::setTestNow($t0->copy()->addHours(25)->addMinutes(23));

        $expected = [
            // name => [held here, pending, reason code (null: no reason), asked by the next run]
            'N'   => [true, true, 'waiting', true],
            'O'   => [true, true, 'waiting', true],
            'F2'  => [true, true, 'last_failed', true],
            'F1'  => [true, true, 'last_failed', false],
            'R'   => [true, true, 'once_an_hour', false],
            'E'   => [true, false, null, false],
            'P'   => [true, false, null, false],
            'M'   => [true, false, null, false],
            'C'   => [true, false, null, false],
            'X'   => [true, false, null, false],
            'V'   => [false, true, null, false],
            'HBd' => [false, false, null, false],
            'HBn' => [false, true, null, false],
            'HBp' => [false, false, null, false],
            'HBm' => [false, false, null, false],
        ];

        $listed = $this->listedById();
        foreach ($ids as $name => $id) {
            $this->assertArrayHasKey($id, $listed, "{$name} is listed");
        }
        foreach ($expected as $name => [$heldHere, $pending, $code]) {
            $item = $listed[$ids[$name]];
            $this->assertSame($heldHere, $item['held_here'], "premise: {$name} held here");
            $this->assertSame($pending, $item['summary_pending'], "{$name}: summary_pending");
            $this->assertSame($code, $item['summary_pending_reason']['code'] ?? null, "{$name}: reason");
            $this->assertSame(
                $this->summaryOf($item),
                $this->summaryOf($this->shownProject($ids[$name], $this->owner)),
                "{$name}: GET /projects/{id} agrees with the list"
            );
        }

        $reasons = self::reasonSentences();
        $this->assertSame(['code' => 'waiting', 'message' => $reasons['waiting']], $listed[$ids['N']]['summary_pending_reason']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNUSABLE], $listed[$ids['F1']]['summary_pending_reason']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNUSABLE], $listed[$ids['F2']]['summary_pending_reason']);
        $once = $listed[$ids['R']]['summary_pending_reason'];
        $this->assertSame($reasons['once_an_hour'], $once['message']);
        $this->assertTrue($t0->copy()->addHours(25)->addMinutes(30)->equalTo(Carbon::parse($once['eligible_at'])), 'R is eligible an hour after its description');

        // The run asks about exactly the projects shown pending and eligible.
        $this->assertSame('queued', $this->describeAndWork());
        $asked = array_map(fn (array $r): string => $this->markerOf($r), array_slice($sa->requests(), 5));
        $eligible = array_keys(array_filter($expected, static fn (array $row): bool => $row[3]));
        sort($asked);
        sort($eligible);
        $this->assertSame($eligible, $asked, 'the run asks about exactly the projects shown pending and eligible');
        $this->assertCount(1, $sb->requests(), 'nothing is asked of B\'s server');

        $after = $this->listedById();
        foreach (['N', 'O', 'F2'] as $name) {
            $this->assertFalse($after[$ids[$name]]['summary_pending'], "{$name} is no longer pending");
        }
        $this->assertSame('once_an_hour', $after[$ids['R']]['summary_pending_reason']['code']);
        $this->assertSame('last_failed', $after[$ids['F1']]['summary_pending_reason']['code']);
        $this->assertSame('nothing', $this->describeAndWork(), 'nothing else is eligible');
    }

    #[Test]
    public function node_wide_reasons_come_first_in_their_order_and_the_run_agrees(): void
    {
        $s = $this->standIn();
        $server = $s->register('S', ['model-one']);
        $s->script(ModelStandIn::empty(), ModelStandIn::ok('Described N1.'), ModelStandIn::status(500));
        $this->chooseModel($server, 'model-one');
        $t0 = Carbon::now('UTC')->addMinute()->startOfSecond();
        $ids = [];

        // F's answer is unusable; then N1, N2, N3 are added, oldest first.
        Carbon::setTestNow($t0);
        $ids['F'] = $this->project('F');
        $perRun = config('project-portfolio.describe_per_run_limit');
        config(['project-portfolio.describe_per_run_limit' => 1]);
        $this->assertSame('queued', $this->describeAndWork());
        config(['project-portfolio.describe_per_run_limit' => $perRun]);
        foreach (['N1', 'N2', 'N3'] as $i => $name) {
            Carbon::setTestNow($t0->copy()->addSeconds($i + 1));
            $ids[$name] = $this->project($name);
        }
        $this->assertReasons($ids, ['F' => 'last_failed', 'N1' => 'waiting', 'N2' => 'waiting', 'N3' => 'waiting']);

        // No model chosen.
        $this->actingAs($this->owner)->deleteJson($this->api('/settings/analysis-model'))->assertStatus(200);
        $this->assertReasons($ids, ['F' => 'no_model', 'N1' => 'no_model', 'N2' => 'no_model', 'N3' => 'no_model']);
        $this->assertSame('no_model', $this->describeAndWork());

        // The chosen server deleted.
        $gone = $this->standIn();
        $goneServer = $gone->register('Gone', ['model-g']);
        $this->chooseModel($goneServer, 'model-g');
        Server::query()->whereKey($goneServer->id)->first()->delete();
        $this->assertReasons($ids, ['F' => 'server_gone', 'N1' => 'server_gone', 'N2' => 'server_gone', 'N3' => 'server_gone']);
        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertCount(0, $gone->requests());

        // Either limit 0.
        $this->chooseModel($server, 'model-one');
        foreach (['describe_per_run_limit', 'describe_daily_limit'] as $key) {
            $was = config('project-portfolio.'.$key);
            config(['project-portfolio.'.$key => 0]);
            $this->assertReasons($ids, ['F' => 'limits_zero', 'N1' => 'limits_zero', 'N2' => 'limits_zero', 'N3' => 'limits_zero']);
            $this->assertSame('limits_zero', $this->describeAndWork());
            config(['project-portfolio.'.$key => $was]);
        }
        $this->assertCount(1, $s->requests(), 'no request while a node-wide reason holds');

        // In progress: read while N1's request is out.
        $seen = null;
        $sweep = null;
        $during = $this->duringTheRequest(function () use ($ids, &$seen, &$sweep): void {
            $seen = $this->reasonCodes($ids);
            $sweep = $this->describe();
        });
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(['F' => 'last_failed', 'N1' => 'in_progress', 'N2' => 'waiting', 'N3' => 'waiting'], $seen);
        $this->assertSame('busy', $sweep, 'the run is busy while a request is out');

        // N2's server error backs the node off: N3 waits for it, the failed ones show their failure.
        $this->assertCount(3, $s->requests(), 'premise: N1 described and N2 asked');
        $this->assertReasons($ids, ['F' => 'last_failed', 'N1' => null, 'N2' => 'last_failed', 'N3' => 'server_backoff']);
        $this->assertSame('backoff', $this->describeAndWork());
        $this->assertCount(3, $s->requests());

        // Past the back-off with the daily count reached: N3 waits for the count;
        // N1, changed within an hour of its description, waits for the hour first.
        file_put_contents($this->dirs['N1'].'/README.md', "Marker-N1. Rewritten.\n");
        $this->scanAt(Carbon::now('UTC')->addMinutes(16), $ids['N1'], $ids['F'], $ids['N2']);
        $this->settleNoteStartingPoints();
        config(['project-portfolio.describe_daily_limit' => 3]);
        $this->assertReasons($ids, ['F' => 'last_failed', 'N1' => 'once_an_hour', 'N2' => 'last_failed', 'N3' => 'daily_limit']);
        $this->assertSame('daily_limit', $this->describeAndWork());
        $this->assertCount(3, $s->requests());

        // The assistant no longer installed: first of all.
        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertReasons($ids, [
            'F' => 'assistant_unavailable', 'N1' => 'assistant_unavailable',
            'N2' => 'assistant_unavailable', 'N3' => 'assistant_unavailable',
        ]);
        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertCount(3, $s->requests());
    }

    #[Test]
    public function a_project_not_yet_checked_is_not_pending_and_is_not_asked_about(): void
    {
        [$s] = $this->chosenStandIn();
        $dir = $this->dir('N');
        $id = $this->add($dir, $this->owner);

        $shown = $this->shownProject($id);
        $this->assertFalse($shown['summary_pending'], 'not pending before its first check');
        $this->assertNull($shown['summary_pending_reason']);
        $this->assertSame('nothing', $this->describe(), 'not a candidate before its first check');
        $this->assertCount(0, $s->requests());

        $this->workUntilEmpty(); // its check
        $this->assertSame('waiting', $this->shownProject($id)['summary_pending_reason']['code']);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests());
    }

    #[Test]
    public function every_action_answer_shows_the_same_summary_as_a_fresh_read(): void
    {
        $id = $this->project('N');
        $unset = $this->shownProject($id);
        $this->assertSame('no_model', $unset['summary_pending_reason']['code'], 'premise: no model chosen yet');

        $this->chosenStandIn();
        $answers = [
            'check'  => $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/check')),
            'rename' => $this->actingAs($this->owner)->patchJson($this->api('/projects/'.$id), ['name' => 'Renamed']),
            'pause'  => $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause')),
            'resume' => $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/resume')),
        ];
        $this->assertSame(['check' => 202, 'rename' => 200, 'pause' => 200, 'resume' => 202], array_map(static fn ($r): int => $r->status(), $answers));

        $this->assertSame(['summary_pending' => false, 'summary_pending_reason' => null], array_intersect_key($answers['pause']->json(), array_flip(['summary_pending', 'summary_pending_reason'])));
        $fresh = $this->summaryOf($this->shownProject($id));
        $this->assertSame('waiting', $fresh['summary_pending_reason']['code'] ?? null, 'premise: waiting once a model is chosen');
        foreach (['check', 'rename', 'resume'] as $action) {
            $this->assertSame($fresh, $this->summaryOf($answers[$action]->json()), "the {$action} answer agrees with a fresh read");
        }

        // A repoint answers with the project as it now is: not checked there yet.
        $move = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $this->dir('NElsewhere')]);
        $move->assertStatus(202);
        $this->assertSame($this->summaryOf($this->shownProject($id)), $this->summaryOf($move->json()), 'the move answer agrees with a fresh read');
        $this->assertFalse($move->json('summary_pending'), 'not pending until checked at its new path');
    }

    // ------------------------------------------------------------------

    /** A plain directory whose README carries "Marker-{name}.". */
    private function dir(string $name): string
    {
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "Marker-{$name}.\n");
        $this->dirs[$name] = $dir;

        return $dir;
    }

    /** A project of the owner's on the current node, added and checked. */
    private function project(string $name): string
    {
        $id = $this->addAndCheck($this->dir($name), $this->owner);
        $this->assertNotNull(
            \Illuminate\Support\Facades\DB::table('project_portfolio_locations')->where('project_id', $id)->value('material_fingerprint'),
            "premise: {$name}'s check found material"
        );

        return $id;
    }

    /** Added, then its directory replaced by a link before the first check: never checked successfully. */
    private function relocatedBeforeItsFirstCheck(string $name): string
    {
        $dir = $this->dir($name);
        $id = $this->add($dir, $this->owner);
        rename($dir, $dir.'-real');
        symlink($dir.'-real', $dir);
        $this->workQueueOnce();
        $row = $this->locationRow($id);
        $this->assertSame('relocated', $row['error_code'], "premise: {$name}'s check was refused");
        $this->assertNull($row['last_success_at'], "premise: {$name} was never checked successfully");

        return $id;
    }

    /** @return array<string, array> GET /projects on the current node, keyed by project id */
    private function listedById(): array
    {
        $byId = [];
        foreach ($this->listedProjects($this->owner)['data'] as $item) {
            $byId[$item['id']] = $item;
        }

        return $byId;
    }

    /** @return array{summary_pending: mixed, summary_pending_reason: mixed, description: mixed} */
    private function summaryOf(array $project): array
    {
        return [
            'summary_pending'        => $project['summary_pending'],
            'summary_pending_reason' => $project['summary_pending_reason'],
            'description'            => $project['description'],
        ];
    }

    /**
     * @param array<string, string> $ids
     * @return array<string, string|null> name => reason code shown by GET /projects
     */
    private function reasonCodes(array $ids): array
    {
        $listed = $this->listedById();

        return array_map(static fn (string $id): ?string => $listed[$id]['summary_pending_reason']['code'] ?? null, $ids);
    }

    /**
     * Each project's reason in the list, with its fixed sentence, and
     * the same in GET /projects/{id}. A null code: not pending.
     *
     * @param array<string, string> $ids
     * @param array<string, string|null> $codes
     */
    private function assertReasons(array $ids, array $codes): void
    {
        $listed = $this->listedById();
        $sentences = self::reasonSentences();
        foreach ($codes as $name => $code) {
            $item = $listed[$ids[$name]];
            $this->assertSame($code !== null, $item['summary_pending'], "{$name}: summary_pending");
            $this->assertSame($code, $item['summary_pending_reason']['code'] ?? null, "{$name}: reason");
            if ($code !== null && isset($sentences[$code])) {
                $this->assertSame($sentences[$code], $item['summary_pending_reason']['message'], "{$name}: the fixed sentence");
            }
            $this->assertSame($this->summaryOf($item), $this->summaryOf($this->shownProject($ids[$name], $this->owner)), "{$name}: GET /projects/{id} agrees");
        }
    }

    /** The project name whose README marker a request carries. */
    private function markerOf(array $request): string
    {
        $this->assertSame(1, preg_match('/Marker-([A-Za-z0-9]+)\./', self::requestText($request), $m), 'each request carries one README marker');

        return $m[1];
    }
}
