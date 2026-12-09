<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * `GET /projects/{id}/change-notes`: the project's change notes, newest
 * first by (`written_at`, `id`), 20 a page, with an opaque cursor for the
 * next page and none on the last; a cursor the endpoint did not give is
 * refused with `422 invalid_cursor` and its fixed sentence; another
 * user's project, a removed one and an unknown id answer the same 404;
 * no sign-in, 401. It answers on every node of the owner, whether or not
 * the node holds the project, and it writes, queues and starts nothing.
 * `GET /projects` reads the notes of the whole list in one query.
 *
 * Projects are added over HTTP and checked through the queue; the notes
 * arrive as a node receives them, through the real `datastream:new-block`.
 */
class ChangeNotesTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const INVALID_CURSOR = [
        'reason'  => 'invalid_cursor',
        'message' => 'That page of change notes could not be found. Reload the project.',
    ];

    private GitRepoBuilder $builder;

    private User $owner;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->owner = $this->makeUser();
        $this->t0 = Carbon::parse('2026-12-10 09:00:00', 'UTC');
        Carbon::setTestNow($this->t0);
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
    public function forty_five_notes_come_in_pages_of_20_20_and_5_newest_first_and_stable_under_equal_times(): void
    {
        $id = $this->checkedProject('heron');
        $expected = $this->notesArrive($id, 45);

        $pages = [];
        $cursor = null;
        do {
            $body = $this->page($id, $cursor);
            $pages[] = $body['data'];
            $this->assertArrayHasKey('next_cursor', $body['meta']);
            $cursor = $body['meta']['next_cursor'];
            $this->assertLessThanOrEqual(3, count($pages), 'the pages end');
        } while ($cursor !== null);

        $this->assertSame([20, 20, 5], array_map('count', $pages), 'pages of 20, 20 and 5');
        $this->assertNull($body['meta']['next_cursor'], 'no cursor on the last page');
        $this->assertSame($expected, array_column(array_merge(...$pages), 'id'), 'newest first by written_at, then id, each note once');

        $first = $pages[0][0];
        $this->assertSame(['id', 'text', 'written_at', 'period_start', 'period_end', 'model', 'change_kind'], array_keys($first), 'the note\'s keys, in order');
        $row = (array) DB::table('project_portfolio_change_notes')->where('id', $first['id'])->first();
        $this->assertSame($row['text'], $first['text']);
        $this->assertTrue(Carbon::parse($row['written_at'], 'UTC')->equalTo(Carbon::parse($first['written_at'])), 'written_at as received');
        $this->assertTrue(Carbon::parse($row['period_start'], 'UTC')->equalTo(Carbon::parse($first['period_start'])), 'period_start as received');
        $this->assertTrue(Carbon::parse($row['period_end'], 'UTC')->equalTo(Carbon::parse($first['period_end'])), 'period_end as received');
        $this->assertSame($row['model'], $first['model']);
        $this->assertSame($row['change_kind'], $first['change_kind']);

        // The same cursor gives the same page again.
        $again = $this->page($id, $this->page($id)['meta']['next_cursor']);
        $this->assertSame($pages[1], $again['data'], 'a page is stable');
    }

    #[Test]
    public function a_cursor_the_endpoint_did_not_give_is_refused_with_its_sentence(): void
    {
        $id = $this->checkedProject('heron');
        $this->notesArrive($id, 25);
        $valid = $this->page($id)['meta']['next_cursor'];
        $this->assertIsString($valid, 'premise: there is a second page');

        $uuid = (string) Str::uuid();
        $malformed = [
            'not base64'          => '%%not-base64%%',
            'no separator'        => base64_encode('2026-12-10 09:00:00'),
            'not a uuid'          => base64_encode('2026-12-10 09:00:00|not-a-uuid'),
            'not a date'          => base64_encode('yesterday|'.$uuid),
            'an impossible date'  => base64_encode('2026-02-30 09:00:00|'.$uuid),
            'another date format' => base64_encode('2026-12-10T09:00:00Z|'.$uuid),
            'three parts'         => base64_encode('2026-12-10 09:00:00|'.$uuid.'|x'),
        ];
        foreach ($malformed as $what => $cursor) {
            $response = $this->actingAs($this->owner)->getJson($this->api('/projects/'.$id.'/change-notes').'?before='.rawurlencode($cursor));
            $this->assertSame(422, $response->status(), "{$what}: 422");
            $this->assertSame(self::INVALID_CURSOR, $response->json(), "{$what}: the reason and its sentence");
        }

        $array = $this->actingAs($this->owner)->getJson($this->api('/projects/'.$id.'/change-notes').'?before[]=x');
        $this->assertSame(422, $array->status(), 'a list instead of a cursor: 422');
        $this->assertSame(self::INVALID_CURSOR, $array->json());

        $this->assertCount(5, $this->page($id, $valid)['data'], 'the cursor the endpoint gave still works');
    }

    #[Test]
    public function another_users_project_a_removed_project_and_an_unknown_id_answer_the_same_404(): void
    {
        $id = $this->checkedProject('heron');
        $removed = $this->checkedProject('removed');
        $this->notesArrive($id, 3);
        $this->notesArrive($removed, 3);
        $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$removed))->assertStatus(204);
        $other = $this->makeUser();

        $unknownId = (string) Str::uuid();
        $answers = [
            'another user\'s project' => [$id, $this->actingAs($other)->getJson($this->api('/projects/'.$id.'/change-notes'))],
            'a removed project'       => [$removed, $this->actingAs($this->owner)->getJson($this->api('/projects/'.$removed.'/change-notes'))],
            'an unknown id'           => [$unknownId, $this->actingAs($this->owner)->getJson($this->api('/projects/'.$unknownId.'/change-notes'))],
        ];
        // The answer names the id asked for; apart from it, they are the same.
        $body = static fn (array $answer): string => str_replace($answer[0], '{id}', (string) $answer[1]->getContent());
        $unknown = $body($answers['an unknown id']);
        $this->assertSame(404, $answers['an unknown id'][1]->status(), 'premise: an unknown id is 404');
        foreach ($answers as $what => $answer) {
            $this->assertSame(404, $answer[1]->status(), "{$what}: 404");
            $this->assertSame($unknown, $body($answer), "{$what}: identical to an unknown id");
            $this->assertStringNotContainsString('Noted', (string) $answer[1]->getContent(), "{$what}: no note in the answer");
        }

        $listed = array_column($this->listedProjects($other)['data'], 'id');
        $this->assertNotContains($id, $listed, 'another user does not see the project or its notes');
    }

    #[Test]
    public function without_a_sign_in_it_answers_401(): void
    {
        $id = $this->checkedProject('heron');
        $this->notesArrive($id, 1);
        $this->app['auth']->forgetGuards();

        $response = $this->getJson($this->api('/projects/'.$id.'/change-notes'));
        $this->assertSame(401, $response->status());
        $this->assertStringNotContainsString('Noted', (string) $response->getContent(), 'no note in the answer');
    }

    #[Test]
    public function it_answers_on_a_node_that_does_not_hold_the_project(): void
    {
        $id = $this->checkedProject('heron');
        $expected = $this->notesArrive($id, 22);
        $onA = [$this->page($id), $this->page($id, $this->page($id)['meta']['next_cursor'])];

        $this->asNode(self::NODE_B);
        $this->assertFalse($this->shownProject($id, $this->owner)['held_here'], 'premise: B does not hold it');
        $first = $this->page($id);
        $second = $this->page($id, $first['meta']['next_cursor']);
        $this->assertSame($onA, [$first, $second], 'the same pages on B');
        $this->assertSame($expected, array_column(array_merge($first['data'], $second['data']), 'id'));
        $this->assertSame($expected[0], $this->shownProject($id, $this->owner)['latest_change_note']['id'], 'and the latest note on the project');
    }

    #[Test]
    public function reading_notes_writes_queues_and_publishes_nothing(): void
    {
        $id = $this->checkedProject('heron');
        $this->notesArrive($id, 25);
        $bridge = $this->enableRecordingBridge();
        $before = $this->everyRow();
        $jobs = DB::table('jobs')->count();

        Carbon::setTestNow($this->t0->copy()->addDay());
        $first = $this->page($id);
        $this->page($id, $first['meta']['next_cursor']);
        $this->actingAs($this->owner)->getJson($this->api('/projects/'.$id.'/change-notes').'?before=nonsense')->assertStatus(422);
        $this->actingAs($this->owner)->getJson($this->api('/projects/'.Str::uuid().'/change-notes'))->assertStatus(404);
        $this->asNode(self::NODE_B);
        $this->page($id);

        $this->assertSame($before, $this->everyRow(), 'no row written, changed or removed');
        $this->assertSame($jobs, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame([], $bridge->published, 'nothing published');
    }

    #[Test]
    public function the_project_list_reads_the_notes_of_every_project_in_one_query(): void
    {
        $few = $this->queriesOnNotesForAListOf(2);
        $many = $this->queriesOnNotesForAListOf(6);

        $this->assertSame(1, $few, 'one note query for a list of 2');
        $this->assertSame($few, $many, 'the same number of note queries for a list of 6 as for 2');
    }

    // ------------------------------------------------------------------

    /** A plain project of the owner's on node A, added over HTTP and checked through the queue. */
    private function checkedProject(string $name): string
    {
        $dir = $this->builder->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} tool.\n");
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/index.txt', "Index.\n");

        return $this->addAndCheck($dir, $this->owner);
    }

    /**
     * $count notes of $projectId arrive from another node through the real
     * `datastream:new-block`, three at a time sharing one `written_at`,
     * applied oldest first but with ids in no particular order. Returns
     * their ids in the order the endpoint must give them.
     *
     * @return list<string>
     */
    private function notesArrive(string $projectId, int $count): array
    {
        $replicas = new ReplicatesRows($this, new RecordingMultiChain());
        $keys = [];
        for ($i = 0; $i < $count; $i++) {
            $writtenAt = $this->t0->copy()->subDays(10)->addHours(intdiv($i, 3) * 2);
            $id = (string) Str::uuid();
            $at = $writtenAt->toDateTimeString();
            $replicas->applyRaw((string) json_encode([
                'tableName' => 'project_portfolio_change_notes',
                'tableData' => [
                    'id'           => $id,
                    'user_id'      => (string) $this->owner->id,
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
            $keys[$id] = $at;
        }

        uksort($keys, static fn (string $a, string $b): int => [$keys[$b], $b] <=> [$keys[$a], $a]);

        return array_keys($keys);
    }

    /** GET /projects/{id}/change-notes as the owner, before $cursor; 200. */
    private function page(string $projectId, ?string $cursor = null): array
    {
        $url = $this->api('/projects/'.$projectId.'/change-notes').($cursor === null ? '' : '?before='.rawurlencode($cursor));
        $response = $this->actingAs($this->owner)->getJson($url);
        $response->assertStatus(200);

        return $response->json();
    }

    /** @return array<string, list<array>> every row of every table, by table */
    private function everyRow(): array
    {
        $rows = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $rows[$table->name] = DB::table($table->name)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    }

    /**
     * A fresh owner with $count projects, each with notes from another
     * node, half of them owing a note here (a change the scan has seen)
     * with no model chosen; the number of queries `GET /projects` makes
     * on the change-notes table.
     */
    private function queriesOnNotesForAListOf(int $count): int
    {
        $this->owner = $this->makeUser();
        $base = $this->t0->copy()->addHours($count);
        $dirs = [];
        for ($i = 0; $i < $count; $i++) {
            Carbon::setTestNow($base->copy()->addSeconds($i));
            $name = 'list-'.$count.'-'.$i;
            $id = $this->checkedProject($name);
            $this->notesArrive($id, 2);
            $dirs[$id] = $this->builder->root().'/'.$name;
        }
        $owing = 0;
        foreach (array_keys($dirs) as $n => $id) {
            if ($n % 2 === 0) {
                file_put_contents($dirs[$id].'/docs/change.txt', "Changed.\n");
                $owing++;
            }
        }
        $this->scanAt($base->copy()->addMinutes(20), ...array_keys($dirs));
        $listed = $this->listedProjects($this->owner)['data'];
        $this->assertCount($count, $listed, 'premise: the list');
        $pending = array_filter($listed, static fn (array $p): bool => $p['summary_pending'] && ($p['summary_pending_reason']['code'] ?? null) === 'no_model' && $p['description'] === null);
        $this->assertCount($count, $pending, 'premise: every project is pending with no model');
        $owed = DB::table('project_portfolio_locations')->whereIn('project_id', array_keys($dirs))->whereNotNull('note_owed_since')->count();
        $this->assertSame($owing, $owed, 'premise: half of them owe a note');

        $queries = 0;
        $counting = true;
        DB::listen(static function ($query) use (&$queries, &$counting): void {
            if ($counting && str_contains($query->sql, 'project_portfolio_change_notes')) {
                $queries++;
            }
        });
        $listed = $this->listedProjects($this->owner)['data'];
        $counting = false;
        $active = $queries;
        foreach ($listed as $project) {
            $this->assertNotNull($project['latest_change_note'], 'premise: every listed project shows its latest note');
        }

        return $active;
    }
}
