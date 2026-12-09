<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * Change notes when the model is unset or unavailable. The scan's facts
 * keep updating exactly as they would without notes; the note waits,
 * the project says why on the node that holds it, the starting point
 * stays where the last note left it, and no other server is ever asked.
 * A server down for hours is tried at most once per scan interval; when
 * it returns, one note covers every change made meanwhile. An answer
 * with no usable text writes no note and is retried only after the
 * project's next check.
 *
 * Everything runs through the real paths: the add and the setting over
 * HTTP, `project-portfolio:scan` and `project-portfolio:describe`
 * through Artisan, the jobs through the database queue, llm-client's
 * real request against stand-in servers, real repositories.
 */
class UnavailableTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const UNREACHABLE = 'The model server could not be reached.';

    /** The location columns a note attempt writes; everything else is what the scan found. */
    private const ATTEMPT_COLUMNS = ['note_attempt_id', 'note_attempted_at', 'note_failed_at', 'note_reason'];

    private GitRepoBuilder $builder;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->start = Carbon::parse('2026-12-10 09:00:00', 'UTC');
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
    public function with_no_model_the_facts_update_exactly_as_before_and_the_note_waits_for_a_model(): void
    {
        $owner = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        $decoy = $this->decoy($owner);

        // Two repositories with the same history, added and checked at the
        // same moment. The second has its note columns put back to the
        // state before notes existed, so its check involves no note.
        $noted = $this->builder->repo('noted');
        $quiet = $this->builder->repo('quiet');
        $notedId = $this->addAndCheck($noted, $owner);
        $quietId = $this->addAndCheck($quiet, $owner);
        $this->describedFirst($notedId, $s);
        $this->assertNotNull($this->projectRow($quietId)['description'], 'premise: both are described');
        $base = $this->noteColumns($notedId);

        $this->actingAs($owner)->deleteJson($this->api('/settings/analysis-model'))->assertStatus(200);
        foreach ([$noted, $quiet] as $dir) {
            $this->builder->commitAt($dir, '2026-12-10T09:05:00Z', 'Add the parser', ['parser.php' => "<?php\n"]);
        }
        $this->clearNoteColumns($quietId);
        $this->scanAt(null, $notedId, $quietId);

        $this->assertSame('Add the parser', $this->projectRow($notedId)['git_last_commit_subject'], 'the facts update');
        $this->assertSame(
            $this->scanFacts($quietId),
            $this->scanFacts($notedId),
            'the same facts and location columns as a check that involves no note'
        );
        $this->assertSame(0, DB::table('jobs')->count(), 'the scan queues nothing');

        $requestsBefore = count($s->requests());
        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertCount($requestsBefore, $s->requests(), 'no request to the server that was chosen before');
        $this->assertSame([], $decoy->requests(), 'no request to the server assigned to every role');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'nothing counted');
        $this->assertSame([], $this->notesOf($notedId, allowEmpty: true), 'no note');

        $after = $this->noteColumns($notedId);
        foreach (['note_base_fingerprint', 'note_base_head_oid', 'note_base_at'] as $column) {
            $this->assertSame($base[$column], $after[$column], "the starting point stays: {$column}");
        }
        $this->assertNotNull($after['note_owed_since'], 'the note is owed');
        $this->assertNull($after['note_reason'], 'nothing failed');

        $shown = $this->shownProject($notedId);
        $this->assertNotNull($shown['description'], 'premise: the description is current');
        $this->assertTrue($shown['summary_pending'], 'the owed note is pending');
        $this->assertSame(['code' => 'no_model', 'message' => self::reasonSentences()['no_model']], $shown['summary_pending_reason'], 'the note waits for a model, and says so');
        $this->assertFalse($this->shownProject($quietId)['summary_pending'], 'premise: the project with nothing owed is not pending');

        // The note comes once a model is chosen again.
        $s->answer(ModelStandIn::ok('The parser was added.'));
        $this->chooseModel($server, 'model-one', $owner);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();
        $text = $this->oneNoteRequest($s);
        $this->assertSame(['Add the parser'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the note covers the change made while unset');
        $this->assertSame('The parser was added.', $this->notesOf($notedId)[0]['text']);
        $this->assertFalse($this->shownProject($notedId)['summary_pending']);
        $this->assertSame([], $decoy->requests());
    }

    #[Test]
    public function with_an_unreachable_server_the_scan_is_as_fast_and_finds_the_same_facts_as_with_no_model(): void
    {
        $owner = $this->makeUser();

        [$unsetFacts, $unsetSeconds, $unsetId] = $this->scannedFacts('alpha', $owner);
        $this->actingAs($owner)->deleteJson($this->api('/projects/'.$unsetId))->assertStatus(204);

        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        [$setFacts, $setSeconds, $setId] = $this->scannedFacts('beta', $owner, function (string $id, string $stage) use ($s, $server): void {
            if ($stage === 'added') {
                $this->describedFirst($id, $s);
                $server->update(['server_url' => ModelStandIn::closedPortUrl()]);

                return;
            }
            $this->assertSame('queued', $this->describeAndWork(), 'premise: a note run starts for the unreachable server');
            $this->assertSame(self::UNREACHABLE, $this->locationRow($id)['note_reason'], 'premise: the note attempt failed');
        });

        $this->assertNotNull($this->locationRow($setId)['note_owed_since'], 'premise: a note is owed');
        $this->assertSame($unsetFacts, $setFacts, 'the same facts and starting point as with no model');
        $this->assertLessThan(10.0, $setSeconds, 'the scan does not wait for the model');
        $this->assertLessThan($unsetSeconds + 5.0, $setSeconds, 'the scan returns as fast as with no model');
        $this->assertSame([], self::noteRequests($s), 'nothing reached the stand-in');
    }

    #[Test]
    public function an_unreachable_server_writes_no_note_asks_no_other_server_and_says_why(): void
    {
        $owner = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        $decoy = $this->decoy($owner);
        $dir = $this->builder->repo('unreachable');
        $id = $this->addAndCheck($dir, $owner);
        $this->describedFirst($id, $s);

        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);
        $before = $this->noteColumns($id);

        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();

        $this->assertSame([], $decoy->requests(), 'no other server is asked');
        $this->assertSame([], self::noteRequests($s), 'nothing reached the stand-in');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note');
        $after = $this->noteColumns($id);
        foreach (['note_base_kind', 'note_base_fingerprint', 'note_base_head_oid', 'note_base_branch', 'note_base_at', 'note_seen_fingerprint', 'note_owed_since'] as $column) {
            $this->assertSame($before[$column], $after[$column], "the starting point stays: {$column}");
        }
        $this->assertSame(self::UNREACHABLE, $after['note_reason']);
        $this->assertNotNull($after['note_failed_at']);
        $this->assertNull($after['note_attempt_id'], 'the attempt is released');
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'it may have reached the server, so it counts');

        $lane = $this->lane();
        $this->assertSame('server_failed', $lane['run_end_reason']);
        $this->assertSame(Carbon::now('UTC')->addMinutes(15)->toDateTimeString(), Carbon::parse($lane['backoff_until'])->toDateTimeString(), 'backed off for one scan interval');

        $shown = $this->shownProject($id);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNREACHABLE], $shown['summary_pending_reason']);
        $this->assertSecretFree((string) $after['note_reason'], $s, $server);
    }

    #[Test]
    public function three_commits_with_the_server_down_for_five_hours_give_one_note_once_it_returns(): void
    {
        $owner = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        $decoy = $this->decoy($owner);
        $dir = $this->builder->repo('outage');
        $id = $this->addAndCheck($dir, $owner);
        $this->describedFirst($id, $s);
        $base = $this->noteColumns($id);
        $interval = (int) config('project-portfolio.scan_interval_minutes');
        $this->assertSame(15, $interval, 'premise: the default scan interval');

        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
        $s->answer(ModelStandIn::ok('Three changes were made.'));
        $from = Carbon::now('UTC')->copy();
        $commits = [5 => 'First change during the outage', 130 => 'Second change during the outage', 255 => 'Third change during the outage'];

        // Five hours, a minute at a time: scan, describe, work the queue.
        $attempts = [];
        $outcomes = [];
        for ($minute = 1; $minute <= 300; $minute++) {
            Carbon::setTestNow($from->copy()->addMinutes($minute)->addSeconds(30));
            if (isset($commits[$minute])) {
                $this->builder->commit($dir, $commits[$minute], ['change-'.$minute.'.txt' => "{$minute}\n"]);
            }
            $this->runScan();
            $outcome = $this->describeAndWork();
            $this->assertNoFailedJobs();
            $outcomes[$minute] = $outcome;
            if ($outcome === 'queued') {
                $attempts[] = $minute;
            }
        }

        $this->assertGreaterThanOrEqual(10, count($attempts), 'the server is retried throughout the outage');
        for ($i = 1, $n = count($attempts); $i < $n; $i++) {
            $this->assertGreaterThanOrEqual($interval, $attempts[$i] - $attempts[$i - 1], 'at most one attempt per scan interval');
        }
        foreach ($outcomes as $minute => $outcome) {
            $this->assertContains($outcome, ['queued', 'backoff', 'nothing'], "minute {$minute}");
        }
        $this->assertContains('backoff', $outcomes, 'the sweep backs off between attempts');

        $counted = DB::table('project_portfolio_description_requests')->where('work', 'note')->orderBy('counted_at')->pluck('counted_at')
            ->map(fn ($at) => intdiv(Carbon::parse($at, 'UTC')->getTimestamp() - $from->getTimestamp(), 60))
            ->all();
        $this->assertSame($attempts, $counted, 'each attempt is counted once, when it was made');
        $this->assertSame([], self::noteRequests($s), 'premise: nothing reached the stand-in while it was unreachable');
        $this->assertSame([], $decoy->requests(), 'no other server is asked');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note during the outage');
        $during = $this->noteColumns($id);
        foreach (['note_base_fingerprint', 'note_base_head_oid', 'note_base_at'] as $column) {
            $this->assertSame($base[$column], $during[$column], "the starting point stays through the outage: {$column}");
        }
        $this->assertSame(['code' => 'last_failed', 'message' => self::UNREACHABLE], $this->shownProject($id)['summary_pending_reason']);

        // The server comes back.
        $server->update(['server_url' => $s->url()]);
        for ($minute = 301; $minute <= 301 + $interval + 1; $minute++) {
            Carbon::setTestNow($from->copy()->addMinutes($minute)->addSeconds(30));
            $this->runScan();
            $this->describeAndWork();
            $this->assertNoFailedJobs();
        }

        $text = $this->oneNoteRequest($s);
        $this->assertSame(array_reverse(array_values($commits)), $this->sectionLines($text, 'COMMIT SUBJECTS'), 'one note covers all three, newest first');
        $notes = $this->notesOf($id);
        $this->assertCount(1, $notes, 'one note');
        $this->assertSame('Three changes were made.', $notes[0]['text']);
        $this->assertSame(
            Carbon::parse($base['note_base_at'])->toDateTimeString(),
            Carbon::parse($notes[0]['period_start'])->toDateTimeString(),
            'the note covers everything since the starting point'
        );
        $shown = $this->shownProject($id);
        $this->assertFalse($shown['summary_pending']);
        $this->assertSame([], $decoy->requests());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unusableAnswers(): array
    {
        return [
            'empty'          => [ModelStandIn::empty(), "The model server's answer could not be used."],
            'reasoning only' => [ModelStandIn::think('Only thinking, no answer.'), "The model's answer had no usable text."],
        ];
    }

    #[Test]
    #[DataProvider('unusableAnswers')]
    public function an_answer_with_no_usable_text_writes_no_note_and_is_retried_only_after_the_next_scan(array $answer, string $sentence): void
    {
        $owner = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), $answer, ModelStandIn::ok('The parser was added.')]);
        $dir = $this->builder->repo('unusable');
        $id = $this->addAndCheck($dir, $owner);
        $this->describedFirst($id, $s);

        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);
        $checkedAt = Carbon::now('UTC')->copy();
        $before = $this->noteColumns($id);
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();
        $this->oneNoteRequest($s);

        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note');
        $after = $this->noteColumns($id);
        foreach (['note_base_fingerprint', 'note_base_head_oid', 'note_base_at', 'note_seen_fingerprint', 'note_owed_since'] as $column) {
            $this->assertSame($before[$column], $after[$column], "the starting point stays: {$column}");
        }
        $this->assertSame($sentence, $after['note_reason']);
        $this->assertSecretFree($sentence, $s, $server);
        $shown = $this->shownProject($id);
        $this->assertTrue($shown['summary_pending'], 'still pending');
        $this->assertSame(['code' => 'last_failed', 'message' => $sentence], $shown['summary_pending_reason']);

        // Every minute until the project's next check: no second request.
        for ($minute = 1; $minute < 15; $minute++) {
            Carbon::setTestNow($checkedAt->copy()->addMinutes($minute));
            $this->runScan();
            $this->assertSame(
                $checkedAt->toDateTimeString(),
                Carbon::parse($this->locationRow($id)['last_checked_at'])->toDateTimeString(),
                "premise: not checked again yet (minute {$minute})"
            );
            $this->assertSame('nothing', $this->describeAndWork(), "no retry before the next check (minute {$minute})");
            $this->assertCount(1, self::noteRequests($s), "no second request before the next check (minute {$minute})");
        }

        $this->scanAt($checkedAt->copy()->addMinutes(15), $id);
        $this->assertSame('queued', $this->describeAndWork(), 'retried after the next check');
        $this->assertNoFailedJobs();
        $this->oneNoteRequest($s, 1, 'the retry: ');
        $this->assertSame('The parser was added.', $this->notesOf($id)[0]['text']);
        $this->assertNull($this->locationRow($id)['note_reason']);
    }

    // ------------------------------------------------------------------

    /** A decoy server assigned to every role for $owner and the installation. */
    private function decoy(User $owner): ModelStandIn
    {
        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $owner->id);
        $decoy->answer(ModelStandIn::ok('The decoy answered.'));

        return $decoy;
    }

    /** Put $projectId's note columns back to the state before notes existed (no starting point, nothing seen or owed). */
    private function clearNoteColumns(string $projectId): void
    {
        $updated = DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $projectId)
            ->update(['note_base_fingerprint' => null, 'note_seen_fingerprint' => null, 'note_owed_since' => null]);
        $this->assertSame(1, $updated, 'premise: one location row cleared');
    }

    /**
     * The project's facts and its location row as the scan wrote them:
     * without ids, names and path, the description's columns, and the
     * note columns.
     *
     * @return array<string, mixed>
     */
    private function scanFacts(string $projectId): array
    {
        $project = $this->projectRow($projectId);
        $location = $this->locationRow($projectId);
        foreach (array_keys($project) as $key) {
            if (in_array($key, ['id', 'user_id', 'name', 'directory_name', 'location_key'], true) || str_starts_with($key, 'description')) {
                unset($project[$key]);
            }
        }
        foreach (array_keys($location) as $key) {
            if (in_array($key, ['project_id', 'path', 'path_hash', 'claim_token'], true)
                || str_starts_with($key, 'describe_') || str_starts_with($key, 'note_')) {
                unset($location[$key]);
            }
        }

        return ['project' => $project, 'location' => $location];
    }

    /**
     * A repository named $name, added and checked at the start; a commit
     * a minute later seen by the check at 16 minutes; $between(id,
     * 'changed') at 17 minutes; another commit at 18 minutes; then one
     * timed scan sweep at 32 minutes. $between(id, 'added') runs right
     * after the add. Returns the facts and starting point (every column
     * but ids, names, path, the description's and the note attempt's),
     * the sweep's wall time and the project id.
     *
     * @return array{0: array<string, mixed>, 1: float, 2: string}
     */
    private function scannedFacts(string $name, User $owner, ?callable $between = null): array
    {
        Carbon::setTestNow($this->start);
        $dir = $this->builder->repo($name);
        $id = $this->addAndCheck($dir, $owner);
        if ($between !== null) {
            $between($id, 'added');
        }

        $this->builder->commitAt($dir, '2026-12-10T09:01:00Z', 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt($this->start->copy()->addMinutes(16), $id);
        $this->assertNotNull($this->locationRow($id)['note_owed_since'], 'premise: the change is owed a note');
        Carbon::setTestNow($this->start->copy()->addMinutes(17));
        if ($between !== null) {
            $between($id, 'changed');
        } else {
            $this->assertSame('no_model', $this->describeAndWork());
        }

        Carbon::setTestNow($this->start->copy()->addMinutes(18));
        $this->builder->commitAt($dir, '2026-12-10T09:18:00Z', 'Add the lexer', ['lexer.php' => "<?php\n"]);

        $at = $this->start->copy()->addMinutes(32);
        Carbon::setTestNow($at);
        $began = microtime(true);
        $this->runScan();
        $seconds = microtime(true) - $began;
        $this->assertSame($at->toDateTimeString(), Carbon::parse($this->locationRow($id)['last_checked_at'])->toDateTimeString(), 'premise: the sweep checked it');

        $project = $this->projectRow($id);
        $location = $this->locationRow($id);
        foreach (array_keys($project) as $key) {
            if (in_array($key, ['id', 'user_id', 'name', 'directory_name', 'location_key'], true) || str_starts_with($key, 'description')) {
                unset($project[$key]);
            }
        }
        foreach (array_keys($location) as $key) {
            if (in_array($key, ['project_id', 'path', 'path_hash', 'claim_token'], true)
                || str_starts_with($key, 'describe_') || in_array($key, self::ATTEMPT_COLUMNS, true)) {
                unset($location[$key]);
            }
        }

        return [['project' => $project, 'location' => $location], $seconds, $id];
    }
}
