<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * Descriptions and change notes share one budget, one lane and one order.
 * A run makes at most the per-run number of requests of both kinds
 * together, the node at most the daily number of both kinds in any
 * rolling 24 hours, and 0 for either turns both off. The order is the
 * same for both kinds: never-described projects first; then work never
 * tried before work tried (a note attempt, even a successful one, makes a
 * project's later notes "tried" for good); among tried work the least
 * recently tried; then the longest waiting (for a note, the later of when
 * it became owed and an hour after the project's latest note); then the
 * project id. A spending ceiling stops only its owner's work and is not
 * counted.
 *
 * Driven through the real paths only: projects added over HTTP and
 * checked through the queue, the setting saved over HTTP, the scan and
 * describe sweeps through Artisan, every job through the database queue
 * and llm-client's real request against a stand-in server; a note written
 * on another node arrives through the real `datastream:new-block`.
 */
class SharedLimitsTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const MODEL = 'model-one';

    private const SPENDING = 'A spending limit has been reached, so the request was not sent.';

    private GitRepoBuilder $builder;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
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
    public function fifteen_descriptions_and_fifteen_notes_take_a_run_of_twenty_and_then_a_run_of_ten(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $owed = $this->owed(['owed' => 15]);
        $fresh = $this->pending(self::names('fresh', 15), 40);
        $this->assertSame(20, (int) config('project-portfolio.describe_per_run_limit'), 'premise: the default per-run limit');
        $before = count($s->requests());
        $runStart = $this->minute(41);

        $this->at(41);
        $this->assertSame('queued', $this->describeAndWork());
        $first = $this->requested($s, $before);
        $this->assertCount(20, $first, 'exactly 20 requests of both kinds in the first run');
        $this->assertSame(
            array_map(static fn (string $name): string => 'description '.$name, array_keys($fresh)),
            array_slice($first, 0, 15),
            'the never-described projects first, the longest waiting first'
        );
        $byId = $this->namesByIdOrder($owed);
        $this->assertSame(
            array_map(static fn (string $name): string => 'note '.$name, array_slice($byId, 0, 5)),
            array_slice($first, 15),
            'then 5 of the notes, equally long waiting and untried, by project id'
        );
        $this->assertSame(20, (int) $this->lane()['run_sent']);
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason'], 'the run ends at its limit');
        $this->assertSame(['description' => 15, 'note' => 5], $this->countedByWork($runStart), 'each request counted with its kind');
        foreach (array_slice($byId, 5) as $name) {
            $shown = $this->shownProject($owed[$name]);
            $this->assertTrue($shown['summary_pending'], "{$name}: held back by the per-run limit, still pending");
            $this->assertSame(['code' => 'waiting', 'message' => self::noteSentence('waiting')], $shown['summary_pending_reason']);
        }

        $this->at(42);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame(
            array_map(static fn (string $name): string => 'note '.$name, array_slice($byId, 5)),
            $this->requested($s, $before + 20),
            'the next run makes the remaining 10 notes'
        );
        $this->assertSame(10, (int) $this->lane()['run_sent']);
        $this->assertSame(['description' => 15, 'note' => 15], $this->countedByWork($runStart));

        $this->at(43);
        $this->assertSame('nothing', $this->describe());
        foreach ($owed as $name => $id) {
            $this->assertCount(1, $this->notesOf($id), "{$name}: one note");
            $this->assertFalse($this->shownProject($id)['summary_pending'], "{$name}: nothing pending");
        }
        foreach ($fresh as $name => $id) {
            $this->assertNotNull($this->projectRow($id)['description'], "{$name}: described");
        }
        $this->assertCount($before + 30, $s->requests(), 'one request per piece of work');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function untried_work_comes_before_tried_work_then_the_least_recently_tried_then_the_longest_waiting_then_the_project_id(): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        // Five projects described together at minute 1.
        $ids = $this->pending(['tried', 'early', 'late', 'tie-a', 'tie-b'], 0);
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());

        // "tried" gets a note at minute 21: its later notes are tried work.
        $this->change('tried', 'first');
        $this->scanAt($this->minute(20), ...array_values($ids));
        $this->at(21);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $this->notesOf($ids['tried']), 'premise: tried has its note');

        // "d" is added at minute 35 and described at minute 40.
        $ids += $this->pending(['d'], 35);
        $this->at(40);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNotNull($this->projectRow($ids['d'])['description'], 'premise: d is described');
        $this->assertSame(
            ['description tried', 'description early', 'description late', 'description tie-a', 'description tie-b', 'note tried', 'description d'],
            $this->requested($s),
            'premise: the history the order is built on'
        );

        // A day later "late" changes first and is seen at T_0; "tried" and
        // "early" change next and are seen at T_a.
        $t0 = $this->minute(26 * 60 - 16);
        $this->change('late', 'first');
        $this->scanAt($t0, ...array_values($ids));
        $ta = $this->minute(26 * 60);
        $this->change('tried', 'second');
        $this->change('early', 'first');
        $this->scanAt($ta, ...array_values($ids));

        // 16 minutes on, d's README, "tie-a" and "tie-b" change and are seen
        // at T_b. A note about "late" written on another node ten minutes
        // before T_b arrives: though owed since T_0, "late" now waits from
        // an hour after that note.
        $tb = $ta->copy()->addMinutes(16);
        file_put_contents($this->dir('d').'/README.md', "Marker d.\nA second version.\n");
        $this->change('tie-a', 'first');
        $this->change('tie-b', 'first');
        $this->replicatedNote($ids['late'], $tb->copy()->subMinutes(10));
        $this->scanAt($tb, ...array_values($ids));
        foreach (['tried', 'early', 'late', 'tie-a', 'tie-b', 'd'] as $name) {
            $this->assertNotNull($this->noteColumns($ids[$name])['note_owed_since'], "premise: {$name} owes a note");
        }
        $this->assertSame($ta->toDateTimeString(), Carbon::parse($this->noteColumns($ids['early'])['note_owed_since'])->toDateTimeString(), 'premise: early is owed since T_a');
        $this->assertSame($t0->toDateTimeString(), Carbon::parse($this->noteColumns($ids['late'])['note_owed_since'])->toDateTimeString(), 'premise: late is owed since T_0, before every other');

        // One request per run, from just after the hour since late's note.
        config(['project-portfolio.describe_per_run_limit' => 1]);
        $before = count($s->requests());
        $minutes = (int) $this->start->diffInMinutes($tb) + 51;
        for ($run = 0; $run < 7; $run++) {
            $this->at($minutes + $run);
            $this->assertSame('queued', $this->describeAndWork(), "run {$run} starts");
        }
        $this->at($minutes + 7);
        $this->assertSame('nothing', $this->describe(), 'everything is done');

        $tied = $this->namesByIdOrder(array_intersect_key($ids, array_flip(['d', 'tie-a', 'tie-b'])));
        $this->assertSame(
            array_merge(
                ['note early'],                                                     // untried, waiting since T_a
                array_map(static fn (string $name): string => 'note '.$name, $tied), // untried, waiting since T_b: by project id
                ['note late'],                                                      // untried, owed since T_0 but waiting since an hour after its note
                ['note tried'],                                                     // tried at minute 21, though waiting since T_a
                ['description d'],                                                  // tried at minute 40, though waiting since minute 40
            ),
            $this->requested($s, $before),
            'untried before tried; among tried the least recently tried; then the longest waiting; then the project id'
        );
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function the_daily_limit_counts_descriptions_and_notes_together(): void
    {
        config(['project-portfolio.describe_daily_limit' => 25]);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $owed = $this->owed(['owed' => 15]);
        // The setup's 15 descriptions are counted a day before the runs below.
        $fresh = $this->pending(self::names('fresh', 15), 24 * 60 + 40);
        $before = count($s->requests());
        $runStart = $this->minute(24 * 60 + 41);

        $this->at(24 * 60 + 41);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount($before + 20, $s->requests(), 'the first run makes 20');
        $this->at(24 * 60 + 42);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount($before + 25, $s->requests(), 'the second run makes 5 more');
        $this->assertSame('daily_limit', $this->lane()['run_end_reason']);
        $this->assertSame(['description' => 15, 'note' => 10], $this->countedByWork($runStart), 'both kinds counted toward the 25');

        $this->at(24 * 60 + 43);
        $this->assertSame('daily_limit', $this->describe());
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued at the daily limit');
        $waiting = array_values(array_filter($owed, fn (string $id): bool => $this->notesOf($id, allowEmpty: true) === []));
        $this->assertCount(5, $waiting, 'five notes are held back');
        foreach ($waiting as $id) {
            $shown = $this->shownProject($id);
            $this->assertTrue($shown['summary_pending']);
            $this->assertSame(['code' => 'daily_limit', 'message' => self::noteSentence('daily_limit')], $shown['summary_pending_reason']);
        }
        foreach ($fresh as $id) {
            $this->assertNotNull($this->projectRow($id)['description']);
        }
        $this->assertNoFailedJobs();
    }

    /** @return array<string, array{0: string}> */
    public static function limits(): array
    {
        return [
            'per-run limit 0' => ['describe_per_run_limit'],
            'daily limit 0'   => ['describe_daily_limit'],
        ];
    }

    #[Test]
    #[DataProvider('limits')]
    public function a_limit_of_zero_turns_off_descriptions_and_notes(string $key): void
    {
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $owed = $this->owed(['owed' => 1])['owed-0'];
        $fresh = $this->pending(['fresh'], 40)['fresh'];
        $before = count($s->requests());
        $counted = DB::table('project_portfolio_description_requests')->count();
        config(['project-portfolio.'.$key => 0]);

        $this->at(41);
        $this->assertSame('limits_zero', $this->describe());
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertCount($before, $s->requests(), 'no request of either kind');
        $this->assertSame($counted, DB::table('project_portfolio_description_requests')->count(), 'nothing counted');
        $this->assertSame([], $this->notesOf($owed, allowEmpty: true));

        $shownNote = $this->shownProject($owed);
        $this->assertTrue($shownNote['summary_pending'], 'the owed note is pending');
        $this->assertSame(['code' => 'limits_zero', 'message' => 'Model work is turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen.'], $shownNote['summary_pending_reason']);
        $shownDescription = $this->shownProject($fresh);
        $this->assertTrue($shownDescription['summary_pending']);
        $this->assertSame(['code' => 'limits_zero', 'message' => self::reasonSentences()['limits_zero']], $shownDescription['summary_pending_reason']);
    }

    #[Test]
    public function a_reached_ceiling_holds_back_its_owners_notes_and_the_others_are_written_in_the_same_run(): void
    {
        $ownerA = $this->makeUser();
        $ownerB = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $ids = $this->owed(['a' => 2, 'b' => 2], [$ownerA, $ownerA, $ownerB, $ownerB]);

        // A spends past a stop-mode ceiling with one real Test (one input
        // token costs 0.10, the answer counts 120 prompt tokens: 12.00).
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::MODEL,
            ['reused_input_rate' => '0.00000000', 'fresh_input_rate' => '100000.00000000', 'output_rate' => '0.00000000'],
            Carbon::now()->subHour(),
        );
        $this->spendAs($ownerA, $server);
        $this->app->make(SpendingCeilingService::class)->upsert(BudgetScope::User, (string) $ownerA->id, [
            'amount'           => '5.00',
            'period_type'      => 'day',
            'enforcement_mode' => 'stop',
        ]);
        $before = count($s->requests());
        $counted = DB::table('project_portfolio_description_requests')->count();

        $this->at(30);
        $this->assertSame('queued', $this->describeAndWork(), 'one run');
        $this->assertNoFailedJobs();

        $this->assertSame(
            ['note b-0', 'note b-1'],
            $this->sorted($this->requested($s, $before)),
            'only B\'s note requests were sent'
        );
        foreach (['b-0', 'b-1'] as $name) {
            $this->assertCount(1, $this->notesOf($ids[$name]), "{$name}: written in the same run");
            $this->assertFalse($this->shownProject($ids[$name], $ownerB)['summary_pending']);
        }
        $refused = 0;
        foreach (['a-0', 'a-1'] as $name) {
            $this->assertSame([], $this->notesOf($ids[$name], allowEmpty: true), "{$name}: no note");
            $shown = $this->shownProject($ids[$name], $ownerA);
            $this->assertTrue($shown['summary_pending'], "{$name}: still pending");
            if ($this->locationRow($ids[$name])['note_reason'] === self::SPENDING) {
                $refused++;
                $this->assertSame(['code' => 'last_failed', 'message' => self::SPENDING], $shown['summary_pending_reason']);
            } else {
                $this->assertSame(['code' => 'waiting', 'message' => self::noteSentence('waiting')], $shown['summary_pending_reason']);
            }
        }
        $this->assertSame(1, $refused, 'A\'s first note was refused, and A was not asked about again in the run');
        $this->assertSame(
            $this->sorted([$ids['b-0'], $ids['b-1']]),
            $this->sorted(DB::table('project_portfolio_description_requests')->where('work', 'note')->pluck('project_id')->map(fn ($id) => (string) $id)->all()),
            'the refused request is not counted'
        );
        $this->assertSame($counted + 2, DB::table('project_portfolio_description_requests')->count());
    }

    // ------------------------------------------------------------------

    /**
     * Plain directories named in $names, each with a README carrying
     * "Marker {name}." and a docs/ folder, added and checked one second
     * apart from minute $minute, as $owners[i] (or a fresh user each).
     *
     * @param list<string> $names
     * @param list<User> $owners
     * @return array<string, string> name => id, in the order added
     */
    private function pending(array $names, int $minute, array $owners = []): array
    {
        $ids = [];
        foreach (array_values($names) as $i => $name) {
            Carbon::setTestNow($this->minute($minute)->addSeconds($i));
            $dir = $this->builder->plainDir($name);
            file_put_contents($dir.'/README.md', "Marker {$name}.\n");
            mkdir($dir.'/docs');
            file_put_contents($dir.'/docs/index.txt', "Index.\n");
            $id = $this->addAndCheck($dir, $owners[$i] ?? null);
            $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: the check found material');
            $ids[$name] = $id;
        }

        return $ids;
    }

    /**
     * For each prefix => count, that many projects {prefix}-{n} added at
     * minute 0, all described by one run at minute 1, then each changed
     * (a file in the folder they already had) and seen by the scan at
     * minute 20: each owes a change note and nothing else.
     *
     * @param array<string, int> $counts
     * @param list<User> $owners
     * @return array<string, string> name => id
     */
    private function owed(array $counts, array $owners = []): array
    {
        $names = [];
        foreach ($counts as $prefix => $count) {
            $names = array_merge($names, self::names($prefix, $count));
        }
        $ids = $this->pending($names, 0, $owners);
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: one run describes them');
        foreach ($ids as $name => $id) {
            $this->assertNotNull($this->projectRow($id)['description'], "premise: {$name} is described");
            $this->change($name, 'first');
        }
        $this->scanAt($this->minute(20), ...array_values($ids));
        foreach ($ids as $name => $id) {
            $this->assertNotNull($this->noteColumns($id)['note_owed_since'], "premise: {$name} owes a note");
            $this->assertNull($this->noteColumns($id)['note_attempted_at'], "premise: {$name} has never been tried");
        }

        return $ids;
    }

    /** @return list<string> {prefix}-0 … {prefix}-{count-1} */
    private static function names(string $prefix, int $count): array
    {
        return array_map(static fn (int $i): string => $prefix.'-'.$i, range(0, $count - 1));
    }

    private function dir(string $name): string
    {
        return $this->builder->root().'/'.$name;
    }

    /** A new file in $name's docs/ folder (top-level names and README unchanged). */
    private function change(string $name, string $file): void
    {
        file_put_contents($this->dir($name).'/docs/'.$file.'.txt', "Changed {$file}.\n");
    }

    /**
     * A change note about $projectId written on another node at $writtenAt,
     * applied here through the real `datastream:new-block`.
     */
    private function replicatedNote(string $projectId, Carbon $writtenAt): void
    {
        $at = $writtenAt->toDateTimeString();
        $raw = (string) json_encode([
            'tableName' => 'project_portfolio_change_notes',
            'tableData' => [
                'id'           => (string) Str::uuid(),
                'user_id'      => (string) $this->projectRow($projectId)['user_id'],
                'project_id'   => $projectId,
                'text'         => 'Written on another node.',
                'written_at'   => $at,
                'period_start' => $writtenAt->copy()->subHour()->toDateTimeString(),
                'period_end'   => $at,
                'model'        => 'model-elsewhere',
                'change_kind'  => 'files',
                'created_at'   => $at,
                'updated_at'   => $at,
                'deleted_at'   => null,
            ],
        ]);
        (new ReplicatesRows($this, new RecordingMultiChain()))->applyRaw($raw);
        $this->assertCount(1, $this->notesOf($projectId), 'premise: the note from another node is here');
    }

    /**
     * Each request $standIn received from the $from-th on, as
     * "description {name}" or "note {name}", in the order received.
     *
     * @return list<string>
     */
    private function requested(ModelStandIn $standIn, int $from = 0): array
    {
        return array_map(function (array $request): string {
            $text = self::requestText($request);
            if (($request['messages'][0]['content'] ?? null) === self::NOTE_INSTRUCTIONS) {
                $this->assertSame(1, preg_match('/^Name: (\S+)$/m', (string) self::noteSection($text, 'PROJECT'), $m), 'a note request names one project');

                return 'note '.$m[1];
            }
            $this->assertSame(1, preg_match('/Marker ([A-Za-z0-9-]+)\./', $text, $m), 'a description request carries one README marker');

            return 'description '.$m[1];
        }, array_slice($standIn->requests(), $from));
    }

    /**
     * The names of $ids ordered by their project ids.
     *
     * @param array<string, string> $ids name => id
     * @return list<string>
     */
    private function namesByIdOrder(array $ids): array
    {
        $this->assertNotSame([], $ids, 'premise: projects to order');
        asort($ids, SORT_STRING);

        return array_keys($ids);
    }

    /** @return array<string, int> the ledger rows counted at or after $since, by kind */
    private function countedByWork(Carbon $since): array
    {
        $counts = DB::table('project_portfolio_description_requests')
            ->where('counted_at', '>=', $since)
            ->selectRaw('work, count(*) as n')
            ->groupBy('work')
            ->pluck('n', 'work')
            ->map(fn ($n) => (int) $n)
            ->all();
        ksort($counts);

        return $counts;
    }

    /** @param list<string> $values @return list<string> */
    private function sorted(array $values): array
    {
        sort($values, SORT_STRING);

        return $values;
    }

    private static function noteSentence(string $code): string
    {
        return [
            'waiting'     => 'Waiting for its turn. Model requests are made one at a time, a limited number each minute.',
            'daily_limit' => 'This node has made its daily number of model requests. Change notes continue as the count drops.',
        ][$code];
    }

    private function minute(int $minutes): Carbon
    {
        return $this->start->copy()->addMinutes($minutes);
    }

    /** Half a minute into minute $minutes, as a sweep would run. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->minute($minutes)->addSeconds(30));
    }

    /** One answered Test as $user, so $user has spent. */
    private function spendAs(User $user, Server $server): void
    {
        $before = DB::table('usage_records')->where('user_id', (string) $user->id)->count();
        $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => self::MODEL,
        ])->assertStatus(202);
        $this->workQueueOnce();

        $response = $this->actingAs($user)->getJson($this->api('/settings/analysis-model/test'));
        $this->assertSame('succeeded', $response->json('state'), 'premise: the test spent');
        $this->assertSame($before + 1, DB::table('usage_records')->where('user_id', (string) $user->id)->count(), 'premise: A has usage');
    }
}
