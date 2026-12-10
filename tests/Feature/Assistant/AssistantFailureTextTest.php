<?php

namespace Tests\Feature\Assistant;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;
use Tests\Feature\Assistant\Concerns\CallsAsAssistant;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PassportTokens;
use Tests\Support\PortfolioOperations;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * What the assistant can be answered when an operation fails, produced by
 * the real route, guard and controller with `app.debug` on and off.
 *
 * - An unknown id, another owner's project and a removed project answer
 *   `404` with one fixed sentence, the same for the three, for the
 *   assistant and for the screens, and for the move's own lookup.
 * - Scan now on a paused project, a project held by another node and a
 *   project whose record this node lost answers the screen's `409`
 *   unchanged; on a missing project it is accepted (`202`) and checked as
 *   from the screen.
 * - Change notes with a cursor it did not issue answers its `422`
 *   unchanged; every operation not offered answers the refusal.
 *
 * No body carries an exception, file, line or trace key, a class name, a
 * segment of the server's or the project's paths, a token, or an id, and
 * every message is at most 255 characters.
 */
class AssistantFailureTextTest extends TestCase
{
    use ScanChecks;
    use CallsAsAssistant;

    private const PAUSED = [
        'reason'  => 'paused',
        'message' => 'This project is paused. Resume it to check it.',
    ];

    private const NOT_ON_THIS_NODE = [
        'reason'  => 'not_on_this_node',
        'message' => 'This project\'s directory is on another of your nodes. Open the portfolio on that node to check, pause or resume it.',
    ];

    private const NEEDS_RE_ADD = [
        'reason'  => 'needs_re_add',
        'message' => 'This node no longer has this project\'s directory on record. Add the same path again to resume checking.',
    ];

    private const INVALID_CURSOR = [
        'reason'  => 'invalid_cursor',
        'message' => 'That page of change notes could not be found. Reload the project.',
    ];

    private ProjectFixtures $fixtures;

    private User $owner;

    private User $other;

    private bool $debugBefore;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        PassportTokens::declareTable();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->debugBefore = (bool) config('app.debug');
    }

    protected function tearDown(): void
    {
        try {
            config(['app.debug' => $this->debugBefore]);
            Carbon::setTestNow();
            $this->fixtures->cleanup();
        } finally {
            parent::tearDown();
        }
    }

    // --- data ---

    /** @return array<string, array{0: bool}> */
    public static function debug(): array
    {
        return ['debug on' => [true], 'debug off' => [false]];
    }

    /** @return array<string, array{0: bool, 1: string}> */
    public static function debugAndOperationsWithAnId(): array
    {
        $cases = [];
        foreach (self::debug() as $label => [$debug]) {
            foreach (PortfolioOperations::offeredRows() as $row) {
                if (str_contains($row[2], '{id}')) {
                    $cases[$label.', '.$row[0]] = [$debug, $row[0]];
                }
            }
        }

        return $cases;
    }

    // --- not found ---

    #[Test]
    #[DataProvider('debugAndOperationsWithAnId')]
    public function an_unknown_id_another_owners_project_and_a_removed_one_answer_the_same_fixed_sentence(bool $debug, string $operationId): void
    {
        $row = PortfolioOperations::row($operationId);
        $theirsDir = $this->fixtures->plainDir('theirs');
        $theirs = $this->add($theirsDir, $this->other);
        $removedDir = $this->fixtures->plainDir('removed');
        $removed = $this->add($removedDir, $this->owner);
        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$removed))->assertStatus(204);
        $this->assertNotNull($this->projectRow($removed)['deleted_at'], 'premise: the project is removed');
        $unknown = (string) Str::uuid();

        config(['app.debug' => $debug]);
        $bodies = [];
        foreach (['assistant', 'screen'] as $who) {
            foreach (['an unknown id' => $unknown, 'another owner\'s project' => $theirs, 'a removed project' => $removed] as $situation => $id) {
                $what = "{$operationId}, {$who}, {$situation}";
                $response = $this->sendAs($this->owner, $who, $row[1], PortfolioOperations::pathFor($row, $id));

                $this->assertSame(404, $response->status(), $what.': '.$response->getContent());
                $this->assertSame(PortfolioOperations::NOT_FOUND, $response->json(), $what.': the fixed not-found body');
                $this->assertSafeBody($response, $what, [$theirsDir, $removedDir], $this->idsOf($id));
                $bodies[$what] = $response->getContent();
            }
        }

        $this->assertCount(1, array_unique($bodies), 'the six answers are the same: '.json_encode($bodies));
    }

    #[Test]
    public function the_move_of_another_owners_project_answers_the_same_fixed_sentence_with_debug_on(): void
    {
        $theirsDir = $this->fixtures->plainDir('theirs');
        $theirs = $this->add($theirsDir, $this->other);
        $target = $this->fixtures->plainDir('move-target');

        config(['app.debug' => true]);
        $response = $this->sendAs($this->owner, 'screen', 'POST', $this->api('/projects/'.$theirs.'/move'), ['path' => $target]);

        $this->assertSame(404, $response->status(), $response->getContent());
        $this->assertSame(PortfolioOperations::NOT_FOUND, $response->json(), 'the fixed not-found body');
        $this->assertSafeBody($response, 'move of another owner\'s project', [$theirsDir, $target], $this->idsOf($theirs));
        $this->assertSame(0, DB::table('project_portfolio_locations')->where('path', $target)->count(), 'nothing was moved');
    }

    /**
     * A project that is not there is an ordinary answer, not an error: the
     * application's real exception handler reports nothing for it, for the
     * three offered lookups and the move. Observed through a reportable
     * callback on that handler, which the handler calls for every exception
     * it reports (premise: a failure thrown by a route in the same group is
     * seen).
     */
    #[Test]
    #[DataProvider('debug')]
    public function a_project_that_is_not_there_is_not_reported_as_an_error(bool $debug): void
    {
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported) {
            $reported[] = get_class($e).': '.$e->getMessage();

            return false;
        });
        config(['app.debug' => $debug]);

        $groupMiddleware = Route::getRoutes()->getByName('projectPortfolio.projects.pause')?->middleware();
        $this->assertNotEmpty($groupMiddleware, 'premise: the package group\'s middleware is known');
        Route::get('api/clarion-app/project-portfolio/report-probe', function () {
            throw new RuntimeException('report probe');
        })->middleware($groupMiddleware);
        $probe = $this->sendAs($this->owner, 'screen', 'GET', $this->api('/report-probe'));
        $this->assertSame(500, $probe->status(), 'premise: the probe fails');
        $this->assertSame([RuntimeException::class.': report probe'], $reported, 'premise: a failure in the group is reported');
        $reported = [];

        $theirs = $this->add($this->fixtures->plainDir('theirs'), $this->other);
        $unknown = (string) Str::uuid();
        foreach (PortfolioOperations::offeredRows() as $row) {
            if (! str_contains($row[2], '{id}')) {
                continue;
            }
            foreach (['assistant', 'screen'] as $who) {
                $response = $this->sendAs($this->owner, $who, $row[1], PortfolioOperations::pathFor($row, $unknown));
                $this->assertSame(404, $response->status(), "{$row[0]}, {$who}: ".$response->getContent());
            }
        }
        $move = $this->sendAs($this->owner, 'screen', 'POST', $this->api('/projects/'.$theirs.'/move'), ['path' => $this->fixtures->plainDir('move-target')]);
        $this->assertSame(404, $move->status(), 'move of another owner\'s project: '.$move->getContent());

        $this->assertSame([], $reported, 'a project that is not there is not reported');
    }

    // --- scan now ---

    #[Test]
    #[DataProvider('debug')]
    public function scan_now_on_a_paused_project_answers_the_screens_refusal(bool $debug): void
    {
        $dir = $this->fixtures->plainDir('paused');
        $id = $this->addAndCheck($dir, $this->owner);
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause'))->assertStatus(200);

        $this->assertConflictForBoth($debug, $id, self::PAUSED, [$dir]);
    }

    #[Test]
    #[DataProvider('debug')]
    public function scan_now_on_a_project_held_by_another_node_answers_the_screens_refusal(bool $debug): void
    {
        $dir = $this->fixtures->plainDir('on-b');
        $this->asNode(self::NODE_B);
        $id = $this->add($dir, $this->owner);
        $this->asNode(self::NODE_A);

        $this->assertConflictForBoth($debug, $id, self::NOT_ON_THIS_NODE, [$dir]);
    }

    #[Test]
    #[DataProvider('debug')]
    public function scan_now_on_a_project_whose_record_this_node_lost_answers_the_screens_refusal(bool $debug): void
    {
        $dir = $this->fixtures->plainDir('lost');
        $id = $this->addAndCheck($dir, $this->owner);
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->delete();

        $this->assertConflictForBoth($debug, $id, self::NEEDS_RE_ADD, [$dir]);
    }

    #[Test]
    #[DataProvider('debug')]
    public function scan_now_on_a_missing_project_is_accepted_and_checked_as_from_the_screen(bool $debug): void
    {
        $dir = $this->fixtures->plainDir('gone');
        file_put_contents($dir.'/a.txt', 'a');
        $id = $this->addAndCheck($dir, $this->owner);
        rename($dir, $dir.'-away');
        $this->makeDue($id);
        $this->runScan();
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'premise: the scan marked the project missing');
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing is queued');

        config(['app.debug' => $debug]);
        $queued = [];
        foreach (['screen', 'assistant'] as $who) {
            Carbon::setTestNow(Carbon::now()->addMinute());
            $checkedBefore = $this->locationRow($id)['last_checked_at'];

            $response = $this->sendAs($this->owner, $who, 'POST', $this->api('/projects/'.$id.'/check'));

            $this->assertSame(202, $response->status(), $who.': scan now on a missing project is accepted: '.$response->getContent());
            $this->assertSame($id, $response->json('id'), $who.': answered with the project');
            $this->assertTrue($response->json('missing'), $who.': the project is shown missing');
            $this->assertArrayNotHasKey('reason', $response->json(), $who.': no failure body');
            $queued[$who] = $this->queuedChecks();
            $this->assertCount(1, $queued[$who], $who.': one check is queued');

            $this->workQueueOnce();
            $this->assertNoFailedJobs();
            $this->assertNotSame($checkedBefore, $this->locationRow($id)['last_checked_at'], $who.': the queued check ran');
            $this->assertTrue((bool) $this->projectRow($id)['missing'], $who.': the check records the project missing');
        }

        $this->assertSame($queued['screen'], $queued['assistant'], 'the assistant queues the check the screen queues');
    }

    // --- change notes and the operations not offered ---

    #[Test]
    #[DataProvider('debug')]
    public function change_notes_with_a_cursor_it_did_not_issue_answer_their_422_unchanged(bool $debug): void
    {
        $dir = $this->fixtures->plainDir('noted');
        $id = $this->addAndCheck($dir, $this->owner);
        $cursor = base64_encode('2026-12-10 09:00:00|not-a-uuid');

        config(['app.debug' => $debug]);
        foreach (['assistant', 'screen'] as $who) {
            $response = $this->sendAs($this->owner, $who, 'GET', $this->api('/projects/'.$id.'/change-notes').'?before='.rawurlencode($cursor));

            $this->assertSame(422, $response->status(), $who.': '.$response->getContent());
            $this->assertSame(self::INVALID_CURSOR, $response->json(), $who.': the change notes\' own refusal, unchanged');
            $this->assertSafeBody($response, $who.', invalid cursor', [$dir], $this->idsOf($id));
        }
    }

    #[Test]
    #[DataProvider('debug')]
    public function every_operation_not_offered_answers_the_assistant_the_refusal(bool $debug): void
    {
        $dir = $this->fixtures->plainDir('kept');
        $id = $this->addAndCheck($dir, $this->owner);

        config(['app.debug' => $debug]);
        foreach (PortfolioOperations::notOfferedRows() as $row) {
            $url = PortfolioOperations::pathFor($row, str_contains($row[2], '{id}') ? $id : null);
            $response = $this->sendAs($this->owner, 'assistant', $row[1], $url);

            $this->assertSame(403, $response->status(), $row[0].': '.$response->getContent());
            $this->assertSame(PortfolioOperations::REFUSAL, $response->json(), $row[0].': the refusal body');
            $this->assertSafeBody($response, $row[0], [$dir], $this->idsOf($id));
        }
    }

    // --- helpers ---

    /**
     * Scan now on $id answers both the assistant and a screen with the
     * screen's 409 $expected, the same body for both.
     *
     * @param array{reason: string, message: string} $expected
     * @param list<string>                           $paths
     */
    private function assertConflictForBoth(bool $debug, string $id, array $expected, array $paths): void
    {
        config(['app.debug' => $debug]);
        $jobs = DB::table('jobs')->count();
        foreach (['screen', 'assistant'] as $who) {
            $response = $this->sendAs($this->owner, $who, 'POST', $this->api('/projects/'.$id.'/check'));

            $this->assertSame(409, $response->status(), $who.': '.$response->getContent());
            $this->assertSame($expected, $response->json(), $who.': the screen\'s refusal, unchanged');
            $this->assertSafeBody($response, $who.', '.$expected['reason'], $paths, $this->idsOf($id));
        }
        $this->assertSame($jobs, DB::table('jobs')->count(), 'a refused scan now queues nothing');
    }

    /** @return list<string> the project id, both owners' ids and both node ids */
    private function idsOf(string $projectId): array
    {
        return [$projectId, (string) $this->owner->id, (string) $this->other->id, self::NODE_A, self::NODE_B];
    }

    private function makeDue(string $id): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->update(['next_check_at' => Carbon::now('UTC')->subMinute()->toDateTimeString(), 'claim_token' => null, 'claimed_until' => null]);
    }

    /** @return list<array{job: string, project: string}> the queued checks, by job class and project */
    private function queuedChecks(): array
    {
        return array_map(static function (array $payload): array {
            $command = unserialize($payload['data']['command']);

            return ['job' => $payload['displayName'], 'project' => (string) $command->projectId];
        }, $this->queuedJobPayloads());
    }
}
