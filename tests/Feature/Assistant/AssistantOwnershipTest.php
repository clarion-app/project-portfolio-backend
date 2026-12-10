<?php

namespace Tests\Feature\Assistant;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Assistant\Concerns\CallsAsAssistant;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PassportTokens;
use Tests\Support\PortfolioOperations;
use Tests\Support\ProjectFixtures;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * The four offered operations act for the owner the assistant works for:
 * the list holds only that owner's projects (an empty list when there are
 * none), show returns the facts the screens show, change notes returns
 * only that project's notes, newest first (an empty list when there are
 * none), and paused, missing, summary-pending and other-node projects are
 * read with their state exactly as a screen reads them. Scan now queues
 * the check the screen queues and changes nothing else.
 *
 * Projects are added over HTTP and checked through the queue; notes arrive
 * as a node receives them, through the real `datastream:new-block`.
 */
class AssistantOwnershipTest extends TestCase
{
    use ScanChecks;
    use CallsAsAssistant;

    /** The keys of a project as the screens read it, in order. */
    private const PROJECT_KEYS = [
        'id', 'name', 'directory_name', 'kind', 'languages', 'manifest', 'activity_state', 'at_risk',
        'paused', 'missing', 'first_seen_at', 'last_change_at', 'git', 'plain', 'file_count',
        'file_count_capped', 'node_id', 'node_name', 'held_here', 'needs_re_add', 'location',
        'description', 'latest_change_note', 'summary_pending', 'summary_pending_reason', 'pull',
    ];

    private ProjectFixtures $fixtures;

    private User $owner;

    private User $other;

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
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        try {
            Carbon::setTestNow();
            $this->fixtures->cleanup();
        } finally {
            parent::tearDown();
        }
    }

    // --- list ---

    #[Test]
    public function the_list_holds_only_the_owners_projects(): void
    {
        $mine = [$this->checked('mine-one', $this->owner), $this->checked('mine-two', $this->owner)];
        $theirs = $this->checked('theirs', $this->other);

        $response = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects'));

        $this->assertSame(200, $response->status(), $response->getContent());
        $ids = array_column($response->json('data'), 'id');
        sort($ids);
        sort($mine);
        $this->assertSame($mine, $ids, 'exactly the owner\'s projects');
        $this->assertNotContains($theirs, $ids, 'another owner\'s project is absent');
    }

    #[Test]
    public function an_owner_with_no_projects_gets_an_empty_list(): void
    {
        $this->checked('theirs', $this->other);

        $response = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects'));

        $this->assertSame(200, $response->status(), 'an empty portfolio is not an error: '.$response->getContent());
        $this->assertSame([], $response->json('data'), 'an empty list');
        $this->assertSame($this->sendAs($this->owner, 'screen', 'GET', $this->api('/projects'))->json(), $response->json(), 'as the screen reads it');
    }

    // --- show ---

    #[Test]
    public function show_returns_the_facts_the_screens_show_and_no_other_key(): void
    {
        $id = $this->checked('heron', $this->owner);

        $assistant = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects/'.$id));
        $screen = $this->sendAs($this->owner, 'screen', 'GET', $this->api('/projects/'.$id));

        $this->assertSame(200, $assistant->status(), $assistant->getContent());
        $this->assertSame(self::PROJECT_KEYS, array_keys($assistant->json()), 'the project\'s keys, no new one');
        $this->assertSame($id, $assistant->json('id'));
        $this->assertSame($screen->json(), $assistant->json(), 'the assistant reads what the screen reads');
    }

    #[Test]
    public function another_owners_project_is_not_found_by_show_change_notes_or_scan_now(): void
    {
        $theirs = $this->checked('theirs', $this->other);
        $this->notesArrive($theirs, $this->other, 2);
        $before = $this->keptColumns($theirs);

        foreach (PortfolioOperations::offeredRows() as $row) {
            if (! str_contains($row[2], '{id}')) {
                continue;
            }
            $response = $this->sendAs($this->owner, 'assistant', $row[1], PortfolioOperations::pathFor($row, $theirs));

            $this->assertSame(404, $response->status(), $row[0].': another owner\'s project answers as not found: '.$response->getContent());
            $this->assertStringNotContainsString('theirs', (string) $response->getContent(), $row[0].': nothing of the other owner\'s project is returned');
            $this->assertStringNotContainsString('Noted', (string) $response->getContent(), $row[0].': none of its notes are returned');
        }

        $this->assertSame(0, DB::table('jobs')->count(), 'no check of the other owner\'s project is queued');
        $this->assertSame($before, $this->keptColumns($theirs), 'the other owner\'s project is unchanged');
    }

    // --- change notes ---

    #[Test]
    public function a_project_with_no_notes_has_an_empty_list(): void
    {
        $id = $this->checked('quiet', $this->owner);
        $elsewhere = $this->checked('noted', $this->owner);
        $this->notesArrive($elsewhere, $this->owner, 2);

        $response = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects/'.$id.'/change-notes'));

        $this->assertSame(200, $response->status(), 'no notes is not an error: '.$response->getContent());
        $this->assertSame([], $response->json('data'), 'an empty list');
        $this->assertNull($response->json('meta.next_cursor'), 'no further page');
    }

    #[Test]
    public function change_notes_hold_only_that_projects_notes_newest_first(): void
    {
        $id = $this->checked('noted', $this->owner);
        $sibling = $this->checked('sibling', $this->owner);
        $theirs = $this->checked('theirs', $this->other);
        $expected = $this->notesArrive($id, $this->owner, 3);
        $this->notesArrive($sibling, $this->owner, 2);
        $this->notesArrive($theirs, $this->other, 2);

        $assistant = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects/'.$id.'/change-notes'));
        $screen = $this->sendAs($this->owner, 'screen', 'GET', $this->api('/projects/'.$id.'/change-notes'));

        $this->assertSame(200, $assistant->status(), $assistant->getContent());
        $this->assertSame($expected, array_column($assistant->json('data'), 'id'), 'only this project\'s notes, newest first');
        $this->assertSame($screen->json(), $assistant->json(), 'as the screen reads them');
    }

    // --- projects in every state ---

    #[Test]
    public function paused_missing_summary_pending_and_other_node_projects_are_read_with_their_state_as_the_screen_reads_them(): void
    {
        $paused = $this->checked('paused', $this->owner);
        $this->actingAs($this->owner)->postJson($this->api('/projects/'.$paused.'/pause'))->assertStatus(200);

        $missingDir = $this->fixtures->root().'/missing';
        $missing = $this->checked('missing', $this->owner);
        rename($missingDir, $missingDir.'-away');
        $this->makeDue($missing);
        $this->runScan();

        $pending = $this->checked('pending', $this->owner);

        $this->asNode(self::NODE_B);
        $elsewhere = $this->checked('elsewhere', $this->owner);
        $this->asNode(self::NODE_A);

        $this->assertTrue((bool) $this->projectRow($paused)['paused'], 'premise: paused');
        $this->assertTrue((bool) $this->projectRow($missing)['missing'], 'premise: missing');

        $list = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects'));
        $this->assertSame(200, $list->status(), $list->getContent());
        $this->assertSame($this->sendAs($this->owner, 'screen', 'GET', $this->api('/projects'))->json(), $list->json(), 'the list as the screen reads it');
        $listed = collect($list->json('data'))->keyBy('id');
        $this->assertSame([$paused, $missing, $pending, $elsewhere], array_values(array_intersect([$paused, $missing, $pending, $elsewhere], $listed->keys()->all())), 'all four are listed');

        $shown = [];
        foreach ([$paused, $missing, $pending, $elsewhere] as $id) {
            $assistant = $this->sendAs($this->owner, 'assistant', 'GET', $this->api('/projects/'.$id));
            $this->assertSame(200, $assistant->status(), $assistant->getContent());
            $this->assertSame($this->sendAs($this->owner, 'screen', 'GET', $this->api('/projects/'.$id))->json(), $assistant->json(), $id.': shown as the screen shows it');
            $this->assertSame($listed[$id], $assistant->json(), $id.': listed as shown');
            $shown[$id] = $assistant->json();
        }

        $this->assertTrue($shown[$paused]['paused'], 'the paused project is shown paused');
        $this->assertTrue($shown[$missing]['missing'], 'the missing project is shown missing');
        $this->assertTrue($shown[$pending]['summary_pending'], 'the summary-pending project is shown pending');
        $this->assertSame('no_model', $shown[$pending]['summary_pending_reason']['code'] ?? null, 'with its reason');
        $this->assertFalse($shown[$elsewhere]['held_here'], 'the other node\'s project is not held here');
        $this->assertSame(self::NODE_B, $shown[$elsewhere]['node_id'], 'and names its holder');
    }

    // --- scan now ---

    #[Test]
    public function scan_now_queues_the_check_the_screen_queues_and_changes_nothing_else(): void
    {
        $id = $this->checked('scanned', $this->owner);
        $settings = DB::table('project_portfolio_settings')->get()->map(fn ($row) => (array) $row)->all();

        $queued = [];
        foreach (['screen', 'assistant'] as $who) {
            $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing is queued');
            $before = $this->keptColumns($id);
            Carbon::setTestNow(Carbon::now()->addMinute());

            $response = $this->sendAs($this->owner, $who, 'POST', $this->api('/projects/'.$id.'/check'));

            $this->assertSame(202, $response->status(), $who.': '.$response->getContent());
            $this->assertSame($id, $response->json('id'), $who.': answered with the project');
            $queued[$who] = $this->queuedChecks();
            $this->assertSame([['job' => \ClarionApp\ProjectPortfolio\Jobs\CheckProjectJob::class, 'project' => $id]], $queued[$who], $who.': exactly the project\'s check is queued');
            $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse($this->locationRow($id)['check_requested_at'])->toDateTimeString(), $who.': the check is requested now');
            $this->assertSame($before, $this->keptColumns($id), $who.': no directory, interval or pulling column changed');
            $this->assertSame($settings, DB::table('project_portfolio_settings')->get()->map(fn ($row) => (array) $row)->all(), $who.': no model setting changed');

            DB::table('jobs')->delete();
        }

        $this->assertSame($queued['screen'], $queued['assistant'], 'the assistant queues the check the screen queues');
    }

    // --- helpers ---

    /** Add $name (a plain directory with one file) for $user over HTTP and check it. Returns the id. */
    private function checked(string $name, User $user): string
    {
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} tool.\n");

        return $this->addAndCheck($dir, $user);
    }

    /**
     * $count notes of $projectId arrive from another node through the real
     * `datastream:new-block`. Returns their ids newest first.
     *
     * @return list<string>
     */
    private function notesArrive(string $projectId, User $user, int $count): array
    {
        $replicas = new ReplicatesRows($this, new RecordingMultiChain());
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $writtenAt = Carbon::now()->subDays(5)->addHours($i);
            $id = (string) Str::uuid();
            $at = $writtenAt->toDateTimeString();
            $replicas->applyRaw((string) json_encode([
                'tableName' => 'project_portfolio_change_notes',
                'tableData' => [
                    'id'           => $id,
                    'user_id'      => (string) $user->id,
                    'project_id'   => $projectId,
                    'text'         => "Noted {$i}.",
                    'written_at'   => $at,
                    'period_start' => $writtenAt->copy()->subHour()->toDateTimeString(),
                    'period_end'   => $writtenAt->copy()->subMinute()->toDateTimeString(),
                    'model'        => 'model-elsewhere',
                    'change_kind'  => 'files',
                    'created_at'   => $at,
                    'updated_at'   => $at,
                    'deleted_at'   => null,
                ],
            ]));
            array_unshift($ids, $id);
        }
        $this->assertSame($count, DB::table('project_portfolio_change_notes')->where('project_id', $projectId)->count(), 'premise: the notes arrived');

        return $ids;
    }

    /**
     * The project's and its location's columns scan now must not change:
     * everything but the due time, the request time and `updated_at`.
     *
     * @return array{project: array<string, mixed>, location: array<string, mixed>}
     */
    private function keptColumns(string $id): array
    {
        $project = $this->projectRow($id);
        $location = $this->locationRow($id);
        unset($project['updated_at'], $location['updated_at'], $location['next_check_at'], $location['check_requested_at']);

        return ['project' => $project, 'location' => $location];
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
