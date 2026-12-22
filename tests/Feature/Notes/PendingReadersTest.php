<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * Every reader of "summary pending" agrees with the run, now that a
 * change note can make a project pending too. Each state is reached
 * through the real paths (add, check now, scan, pause, a move, the
 * setting over HTTP and the describe run itself with a stand-in model),
 * then read back through `GET /projects`, `GET /projects/{id}` and the
 * action answers; the projects the next run asks about are compared with
 * the ones shown pending and eligible.
 *
 * On the node that holds it, a project is pending for its note when it
 * has been checked, a note is owed and the hourly rule is open; waiting
 * only for the hourly rule is not pending, nor is a paused or missing
 * project. Elsewhere only the description's rule applies. When both are
 * pending, the reason that comes first in the fixed order is shown, the
 * description's on a tie; a note's reason carries the note's sentence.
 */
class PendingReadersTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const UNUSABLE = "The model server's answer could not be used.";

    private const HTTP_500 = 'The model server refused or failed the request (HTTP 500).';

    /** The sentences of a note's reasons. */
    private const NOTE = [
        'assistant_unavailable' => 'The assistant is not installed on this node, so change notes cannot be written here.',
        'no_model'              => 'No analysis model is chosen on this node. Choose one in the portfolio\'s Settings.',
        'server_gone'           => 'The chosen model server no longer exists on this node. Choose another in the portfolio\'s Settings.',
        'limits_zero'           => 'Model work is turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen.',
        'in_progress'           => 'A change note is being written now.',
        'server_backoff'        => 'The chosen model server failed recently. Change notes resume after a short pause.',
        'daily_limit'           => 'This node has made its daily number of model requests. Change notes continue as the count drops.',
        'waiting'               => 'Waiting for its turn. Model requests are made one at a time, a limited number each minute.',
    ];

    private GitRepoBuilder $builder;

    private User $owner;

    private Carbon $start;

    /** @var array<string, string> project name => directory */
    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->owner = $this->makeUser();
        $this->start = Carbon::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        try {
            $this->stopStandIns();
        } finally {
            Carbon::setTestNow();
            $this->builder->cleanup();
            parent::tearDown();
        }
    }

    #[Test]
    public function the_projects_shown_pending_for_a_note_and_eligible_are_the_ones_the_run_asks_about(): void
    {
        $sb = $this->standIn();
        $serverB = $sb->register('SB', ['model-b']);
        $sb->answer(ModelStandIn::ok('Written on B.'));
        $this->asNode(self::NODE_B);
        $this->chooseModel($serverB, 'model-b');
        $this->asNode(self::NODE_A);
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.')]);
        $ids = [];

        // Minute 0: added and checked; NEVER's first check is refused.
        foreach (['OPEN', 'HOUR', 'FAILA', 'FAILB', 'PAUSED', 'MISSING', 'BOTH', 'QUIET'] as $i => $name) {
            Carbon::setTestNow($this->minute(0)->addSeconds($i));
            $ids[$name] = $this->project($name);
        }
        $ids['NEVER'] = $this->neverChecked('NEVER');
        $this->asNode(self::NODE_B);
        $ids['NHN'] = $this->project('NHN');

        // Minute 1: each node describes what it holds.
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: B describes NHN');
        $this->asNode(self::NODE_A);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: A describes its projects');
        foreach (['OPEN', 'HOUR', 'FAILA', 'FAILB', 'PAUSED', 'MISSING', 'BOTH', 'QUIET'] as $name) {
            $this->assertNotNull($this->projectRow($ids[$name])['description'], "premise: {$name} is described");
        }

        // Minute 17: NHN is noted on B (and NH0 added there after that run), HOUR on A.
        $this->asNode(self::NODE_B);
        $this->change('NHN', 'one');
        $this->scanOnB($this->minute(17), $ids['NHN']);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: B notes NHN');
        $ids['NH0'] = $this->project('NH0');
        $this->asNode(self::NODE_A);
        $this->change('HOUR', 'one');
        $this->scanAt($this->minute(17), $ids['HOUR']);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: A notes HOUR');
        $this->assertCount(1, $this->notesOf($ids['HOUR']), 'premise: HOUR has a note from minute 17');

        // Minute 33: NHN owes another note on B; HOUR changes again within
        // its hour; FAILA's and FAILB's notes fail on A.
        $this->asNode(self::NODE_B);
        $this->change('NHN', 'two');
        $this->scanOnB($this->minute(33), $ids['NHN']);
        $this->assertNotNull($this->noteColumns($ids['NHN'], self::NODE_B)['note_owed_since'], 'premise: NHN owes a note on B');
        $this->asNode(self::NODE_A);
        $this->change('HOUR', 'two');
        $this->change('FAILA', 'one');
        $this->change('FAILB', 'one');
        $this->scanAt($this->minute(33), $ids['HOUR'], $ids['FAILA'], $ids['FAILB']);
        $s->answer(ModelStandIn::empty());
        $this->assertSame('queued', $this->describeAndWork());
        foreach (['FAILA', 'FAILB'] as $name) {
            $this->assertSame(self::UNUSABLE, $this->noteColumns($ids[$name])['note_reason'], "premise: {$name}'s note failed");
        }
        $this->assertCount(1, $this->notesOf($ids['HOUR']), 'premise: HOUR waits for its hour');
        $this->assertNotNull($this->noteColumns($ids['HOUR'])['note_owed_since'], 'premise: HOUR owes a note');

        // Minute 40: changes seen by "check now" (FAILA checked again after its failure, FAILB not).
        $s->answer(ModelStandIn::ok('Noted.'));
        Carbon::setTestNow($this->minute(40));
        $this->change('OPEN', 'one');
        $this->change('PAUSED', 'one');
        $this->change('BOTH', 'one');
        file_put_contents($this->dirs['BOTH'].'/README.md', "Marker BOTH. Rewritten.\n");
        rename($this->dirs['MISSING'], $this->dirs['MISSING'].'-gone');
        foreach (['OPEN', 'PAUSED', 'BOTH', 'MISSING', 'FAILA'] as $name) {
            $this->actingAs($this->owner)->postJson($this->api('/projects/'.$ids[$name].'/check'))->assertStatus(202);
        }
        $this->workUntilEmpty();
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$ids['PAUSED'].'/pause'))->assertStatus(200);
        $this->assertTrue((bool) $this->projectRow($ids['MISSING'])['missing'], 'premise: MISSING\'s check found it gone');
        foreach (['OPEN', 'PAUSED', 'BOTH'] as $name) {
            $this->assertNotNull($this->noteColumns($ids[$name])['note_owed_since'], "premise: {$name} owes a note");
        }
        $this->assertNotSame($this->locationRow($ids['BOTH'])['material_fingerprint'], $this->projectRow($ids['BOTH'])['description_fingerprint'], 'premise: BOTH needs a description too');

        $this->at(41);
        $expected = [
            // name => [held here, pending, reason code (null: none), its note asked by the next run]
            'OPEN'    => [true, true, 'waiting', true],
            'HOUR'    => [true, false, null, false],
            'FAILA'   => [true, true, 'last_failed', true],
            'FAILB'   => [true, true, 'last_failed', false],
            'PAUSED'  => [true, false, null, false],
            'MISSING' => [true, false, null, false],
            'BOTH'    => [true, true, 'once_an_hour', true],
            'QUIET'   => [true, false, null, false],
            'NEVER'   => [true, false, null, false],
            'NHN'     => [false, false, null, false],
            'NH0'     => [false, true, null, false],
        ];
        $listed = $this->listedById();
        foreach ($expected as $name => [$heldHere, $pending, $code]) {
            $this->assertArrayHasKey($ids[$name], $listed, "{$name} is listed");
            $item = $listed[$ids[$name]];
            $this->assertSame($heldHere, $item['held_here'], "premise: {$name} held here");
            $this->assertSame($pending, $item['summary_pending'], "{$name}: summary_pending");
            $this->assertSame($code, $item['summary_pending_reason']['code'] ?? null, "{$name}: reason");
            $this->assertSame($this->summaryOf($item), $this->summaryOf($this->shownProject($ids[$name], $this->owner)), "{$name}: GET /projects/{id} agrees with the list");
        }
        $this->assertSame(['code' => 'waiting', 'message' => self::NOTE['waiting']], $listed[$ids['OPEN']]['summary_pending_reason']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNUSABLE], $listed[$ids['FAILA']]['summary_pending_reason']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNUSABLE], $listed[$ids['FAILB']]['summary_pending_reason']);
        $this->assertSame(self::reasonSentences()['once_an_hour'], $listed[$ids['BOTH']]['summary_pending_reason']['message']);
        $this->assertNotNull($listed[$ids['NHN']]['latest_change_note'], 'premise: NHN has a note written on B');

        // The run asks for exactly the notes shown pending and eligible, and for no description.
        $before = count($s->requests());
        $this->assertSame('queued', $this->describeAndWork());
        $asked = $this->askedNotes($s, $before);
        $this->assertSame(count($asked), count($s->requests()) - $before, 'only change notes are asked for');
        $eligible = array_keys(array_filter($expected, static fn (array $row): bool => $row[3]));
        sort($eligible);
        $this->assertSame($eligible, $asked, 'the run asks about exactly the notes shown pending and eligible');
        $this->assertCount(2, $sb->requests(), 'nothing more is asked of B\'s server');

        $after = $this->listedById();
        foreach (['OPEN', 'FAILA'] as $name) {
            $this->assertFalse($after[$ids[$name]]['summary_pending'], "{$name} is no longer pending");
        }
        $this->assertSame('once_an_hour', $after[$ids['BOTH']]['summary_pending_reason']['code'] ?? null, 'BOTH still waits for its description');
        $this->assertSame('last_failed', $after[$ids['FAILB']]['summary_pending_reason']['code'] ?? null);
        $this->assertSame('nothing', $this->describeAndWork(), 'nothing else is eligible');

        // An hour after HOUR's note it is pending, and asked about.
        $this->at(78);
        $this->assertSame(['code' => 'waiting', 'message' => self::NOTE['waiting']], $this->listedById()[$ids['HOUR']]['summary_pending_reason'], 'HOUR is pending once its hour is over');
        $before = count($s->requests());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame(['HOUR'], $this->askedNotes($s, $before), 'and is the one asked about');
    }

    #[Test]
    public function node_wide_reasons_for_a_note_come_first_in_their_order_with_the_notes_sentences_and_the_run_agrees(): void
    {
        $s = $this->standIn();
        $server = $s->register('S', ['model-one']);
        $s->answer(ModelStandIn::ok('Described.'));
        $this->chooseModel($server, 'model-one');
        $ids = [];
        foreach (['N1', 'N2', 'N3'] as $i => $name) {
            Carbon::setTestNow($this->minute(0)->addSeconds($i));
            $ids[$name] = $this->project($name);
        }
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: described');
        foreach (array_keys($ids) as $name) {
            $this->change($name, 'one');
        }
        $this->scanAt($this->minute(20), ...array_values($ids));
        $this->assertNoteReasons($ids, ['N1' => 'waiting', 'N2' => 'waiting', 'N3' => 'waiting']);

        // No model chosen.
        $this->actingAs($this->owner)->deleteJson($this->api('/settings/analysis-model'))->assertStatus(200);
        $this->assertNoteReasons($ids, ['N1' => 'no_model', 'N2' => 'no_model', 'N3' => 'no_model']);
        $this->assertSame('no_model', $this->describeAndWork());

        // The chosen server deleted.
        $gone = $this->standIn();
        $goneServer = $gone->register('Gone', ['model-g']);
        $this->chooseModel($goneServer, 'model-g');
        Server::query()->whereKey($goneServer->id)->first()->delete();
        $this->assertNoteReasons($ids, ['N1' => 'server_gone', 'N2' => 'server_gone', 'N3' => 'server_gone']);
        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertCount(0, $gone->requests());

        // Either limit 0.
        $this->chooseModel($server, 'model-one');
        foreach (['describe_per_run_limit', 'describe_daily_limit'] as $key) {
            $was = config('project-portfolio.'.$key);
            config(['project-portfolio.'.$key => 0]);
            $this->assertNoteReasons($ids, ['N1' => 'limits_zero', 'N2' => 'limits_zero', 'N3' => 'limits_zero']);
            $this->assertSame('limits_zero', $this->describeAndWork());
            config(['project-portfolio.'.$key => $was]);
        }
        $this->assertSame([], self::noteRequests($s), 'no note asked for while a node-wide reason holds');

        // In progress: read while the first note's request is out; the second fails and backs the node off.
        $s->script(ModelStandIn::ok('Noted first.'), ModelStandIn::status(500));
        $seen = null;
        $sweep = null;
        $during = $this->duringTheRequest(function () use ($ids, &$seen, &$sweep): void {
            $seen = $this->noteReasonCodes($ids);
            $sweep = $this->describe();
        });
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertRanDuringTheRequest($during);
        $asked = $this->askedNotes($s, 0, sorted: false);
        $this->assertCount(2, $asked, 'premise: two notes asked for before the server failed');
        [$inProgress, $failed] = $asked;
        $waiting = array_values(array_diff(array_keys($ids), $asked))[0];
        $expectedSeen = [$inProgress => 'in_progress', $failed => 'waiting', $waiting => 'waiting'];
        ksort($expectedSeen);
        ksort($seen);
        $this->assertSame($expectedSeen, $seen, 'while the first note is asked for');
        $this->assertSame(self::NOTE['in_progress'], $this->sentenceSeen, 'the in-progress sentence is the note\'s');
        $this->assertSame('busy', $sweep, 'the run is busy while a request is out');

        $this->assertNoteReasons($ids, [$inProgress => null, $failed => 'last_failed', $waiting => 'server_backoff']);
        $this->assertSame(self::HTTP_500, $this->listedById()[$ids[$failed]]['summary_pending_reason']['message']);
        $this->assertSame('backoff', $this->describeAndWork());
        $this->assertCount(2, self::noteRequests($s));

        // Past the back-off with the daily count reached.
        Carbon::setTestNow($this->minute(60));
        config(['project-portfolio.describe_daily_limit' => DB::table('project_portfolio_description_requests')->count()]);
        $this->assertNoteReasons($ids, [$inProgress => null, $failed => 'last_failed', $waiting => 'daily_limit']);
        $this->assertSame('daily_limit', $this->describeAndWork());

        // The assistant no longer installed: first of all.
        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertNoteReasons($ids, [$inProgress => null, $failed => 'assistant_unavailable', $waiting => 'assistant_unavailable']);
        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertCount(2, self::noteRequests($s), 'nothing more asked');
    }

    #[Test]
    public function with_a_description_and_a_note_both_pending_the_first_reason_in_the_order_is_shown_the_descriptions_on_a_tie(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Described.')]);
        $id = $this->project('BOTH');
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: described');

        // A day later both the README and a docs file change.
        $this->change('BOTH', 'one');
        file_put_contents($this->dirs['BOTH'].'/README.md', "Marker BOTH. Rewritten.\n");
        $this->scanAt($this->minute(25 * 60), $id);
        $this->assertNotNull($this->noteColumns($id)['note_owed_since'], 'premise: a note is owed');
        $desc = self::reasonSentences();

        $this->assertReasonOf($id, 'waiting', $desc['waiting'], 'both waiting');

        foreach (['describe_per_run_limit', 'describe_daily_limit'] as $key) {
            $was = config('project-portfolio.'.$key);
            config(['project-portfolio.'.$key => 0]);
            $this->assertReasonOf($id, 'limits_zero', $desc['limits_zero'], "{$key} 0, a tie");
            config(['project-portfolio.'.$key => $was]);
        }

        // Another project's description, asked for now, reaches a daily limit of 1.
        $other = $this->project('OTHER');
        $perRun = config('project-portfolio.describe_per_run_limit');
        config(['project-portfolio.describe_per_run_limit' => 1]);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: OTHER is described first');
        config(['project-portfolio.describe_per_run_limit' => $perRun]);
        $this->assertNotNull($this->projectRow($other)['description'], 'premise: OTHER was the one asked for');
        $was = config('project-portfolio.describe_daily_limit');
        config(['project-portfolio.describe_daily_limit' => 1]);
        $this->assertReasonOf($id, 'daily_limit', $desc['daily_limit'], 'the daily count reached, a tie');
        config(['project-portfolio.describe_daily_limit' => $was]);

        // A never-described project goes first and its server error backs
        // the node off: both back off, a tie.
        $failing = $this->project('FAILING');
        $s->answer(ModelStandIn::status(500));
        config(['project-portfolio.describe_per_run_limit' => 1]);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame(self::HTTP_500, $this->locationRow($failing)['describe_reason'], 'premise: FAILING\'s description failed');
        $this->assertReasonOf($id, 'server_backoff', $desc['server_backoff'], 'both back off, a tie');

        // Past the back-off the note goes first (never tried) and its answer
        // is unusable: the note's last_failed comes before the description's waiting.
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(16));
        $s->answer(ModelStandIn::empty());
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, self::noteRequests($s), 'premise: the note was asked for');
        $this->assertReasonOf($id, 'last_failed', self::UNUSABLE, 'the note failed, the description waits');

        // Then the description fails too: both failed, the description's on a tie.
        $s->answer(ModelStandIn::status(500));
        $this->assertSame('queued', $this->describeAndWork());
        config(['project-portfolio.describe_per_run_limit' => $perRun]);
        $this->assertSame(self::HTTP_500, $this->locationRow($id)['describe_reason'], 'premise: the description failed');
        $this->assertReasonOf($id, 'last_failed', self::HTTP_500, 'both failed: the description\'s on a tie');

        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertReasonOf($id, 'assistant_unavailable', $desc['assistant_unavailable'], 'no assistant, a tie');
    }

    #[Test]
    public function every_action_answer_shows_the_same_summary_as_a_fresh_read_for_a_pending_note(): void
    {
        $this->chosenStandIn([ModelStandIn::ok('Described.')]);
        $id = $this->project('N');
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: described');
        $this->change('N', 'one');
        $this->scanAt($this->minute(20), $id);
        $this->assertSame(['code' => 'waiting', 'message' => self::NOTE['waiting']], $this->shownProject($id)['summary_pending_reason'], 'premise: pending for its note');

        $answers = [
            'check'  => $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/check')),
            'rename' => $this->actingAs($this->owner)->patchJson($this->api('/projects/'.$id), ['name' => 'Renamed']),
        ];
        $this->assertSame(['check' => 202, 'rename' => 200], array_map(static fn ($r): int => $r->status(), $answers));
        $fresh = $this->summaryOf($this->shownProject($id));
        $this->assertTrue($fresh['summary_pending'], 'premise: still pending');
        foreach ($answers as $action => $answer) {
            $this->assertSame($fresh, $this->summaryOf($answer->json()), "the {$action} answer agrees with a fresh read");
        }

        $pause = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause'));
        $pause->assertStatus(200);
        $this->assertFalse($pause->json('summary_pending'), 'the pause answer: not pending');
        $this->assertSame($this->summaryOf($this->shownProject($id)), $this->summaryOf($pause->json()));

        $resume = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/resume'));
        $resume->assertStatus(202);
        $this->assertTrue($resume->json('summary_pending'), 'the resume answer: pending again');
        $this->assertSame($this->summaryOf($this->shownProject($id)), $this->summaryOf($resume->json()));

        $move = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $this->dir('N-elsewhere')]);
        $move->assertStatus(202);
        $this->assertFalse($move->json('summary_pending'), 'not pending at its new path until checked there');
        $this->assertSame($this->summaryOf($this->shownProject($id)), $this->summaryOf($move->json()), 'the move answer agrees with a fresh read');
    }

    // ------------------------------------------------------------------

    /** The last in-progress sentence noteReasonCodes() saw. */
    private ?string $sentenceSeen = null;

    private function minute(int $minutes): Carbon
    {
        return $this->start->copy()->addMinutes($minutes);
    }

    /** Half a minute into minute $minutes, as a sweep would run. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->minute($minutes)->addSeconds(30));
    }

    /** A plain directory whose README carries "Marker {name}." and which has a docs/ folder. */
    private function dir(string $name): string
    {
        $dir = $this->builder->plainDir($name);
        file_put_contents($dir.'/README.md', "Marker {$name}.\n");
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/index.txt', "Index.\n");
        $this->dirs[$name] = $dir;

        return $dir;
    }

    /** A project of the owner's on the current node, added and checked. */
    private function project(string $name): string
    {
        $id = $this->addAndCheck($this->dir($name), $this->owner);
        $this->assertNotNull($this->locationRow($id, (string) config('clarion.node_id'))['note_base_fingerprint'], "premise: {$name}'s check set a starting point");

        return $id;
    }

    /** Added, then its directory replaced by a link before the first check: never checked successfully. */
    private function neverChecked(string $name): string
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

    /** One scan sweep on node B (the current node) at $at, which must check $id there. */
    private function scanOnB(Carbon $at, string $id): void
    {
        Carbon::setTestNow($at);
        $this->runScan();
        $this->assertTrue($at->equalTo(Carbon::parse($this->locationRow($id, self::NODE_B)['last_checked_at'])), 'premise: B\'s sweep checked it');
    }

    /** A new file in $name's docs/ folder (top-level names and README unchanged). */
    private function change(string $name, string $file): void
    {
        file_put_contents($this->dirs[$name].'/docs/'.$file.'.txt', "Changed {$file}.\n");
    }

    /** @return array<string, array> GET /projects on the current node, keyed by project id */
    private function listedById(): array
    {
        return array_column($this->listedProjects($this->owner)['data'], null, 'id');
    }

    /** @return array{summary_pending: mixed, summary_pending_reason: mixed, latest_change_note: mixed} */
    private function summaryOf(array $project): array
    {
        return [
            'summary_pending'        => $project['summary_pending'],
            'summary_pending_reason' => $project['summary_pending_reason'],
            'latest_change_note'     => $project['latest_change_note'],
        ];
    }

    /**
     * The project names of the change-note requests $standIn received
     * from the $from-th request on, sorted (or in the order asked).
     *
     * @return list<string>
     */
    private function askedNotes(ModelStandIn $standIn, int $from, bool $sorted = true): array
    {
        $names = [];
        foreach (array_slice($standIn->requests(), $from) as $request) {
            if (($request['messages'][0]['content'] ?? null) !== self::NOTE_INSTRUCTIONS) {
                continue;
            }
            $this->assertSame(1, preg_match('/^Name: (\S+)$/m', (string) self::noteSection(self::requestText($request), 'PROJECT'), $m), 'a note request names one project');
            $names[] = $m[1];
        }
        if ($sorted) {
            sort($names);
        }

        return $names;
    }

    /**
     * @param array<string, string> $ids
     * @return array<string, string|null> name => reason code shown by GET /projects
     */
    private function noteReasonCodes(array $ids): array
    {
        $listed = $this->listedById();
        $codes = [];
        foreach ($ids as $name => $id) {
            $reason = $listed[$id]['summary_pending_reason'];
            $codes[$name] = $reason['code'] ?? null;
            if (($reason['code'] ?? null) === 'in_progress') {
                $this->sentenceSeen = $reason['message'];
            }
        }

        return $codes;
    }

    /**
     * Each project's reason in the list (a null code: not pending), with
     * the note's fixed sentence where it has one, and the same in
     * GET /projects/{id}.
     *
     * @param array<string, string> $ids
     * @param array<string, string|null> $codes
     */
    private function assertNoteReasons(array $ids, array $codes): void
    {
        $listed = $this->listedById();
        foreach ($codes as $name => $code) {
            $item = $listed[$ids[$name]];
            $this->assertSame($code !== null, $item['summary_pending'], "{$name}: summary_pending");
            $this->assertSame($code, $item['summary_pending_reason']['code'] ?? null, "{$name}: reason");
            if ($code !== null && isset(self::NOTE[$code])) {
                $this->assertSame(self::NOTE[$code], $item['summary_pending_reason']['message'], "{$name}: the note's sentence");
            }
            $this->assertSame($this->summaryOf($item), $this->summaryOf($this->shownProject($ids[$name], $this->owner)), "{$name}: GET /projects/{id} agrees");
        }
    }

    /** The project is pending with exactly {code, message} in the list and in GET /projects/{id}. */
    private function assertReasonOf(string $id, string $code, string $message, string $context): void
    {
        $item = $this->listedById()[$id];
        $this->assertTrue($item['summary_pending'], "{$context}: pending");
        $this->assertSame(['code' => $code, 'message' => $message], array_intersect_key((array) $item['summary_pending_reason'], ['code' => 1, 'message' => 1]), "{$context}: the reason");
        $this->assertSame($this->summaryOf($item), $this->summaryOf($this->shownProject($id, $this->owner)), "{$context}: GET /projects/{id} agrees");
    }
}
