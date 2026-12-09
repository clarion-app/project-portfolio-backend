<?php

namespace Tests\Feature\Describe;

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
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * The limits keep cost and load bounded: a run makes at most the per-run
 * number of requests, the node at most the daily number in any rolling
 * 24 hours, and 0 for either turns descriptions off. Work held back stays
 * pending and is picked up by later runs, never-described projects first,
 * then the least recently tried, then the longest waiting. A failed project
 * waits for its next scan; a request a spending ceiling refused is not
 * counted; an attempt on an unreachable server is.
 *
 * Driven through the real paths only: projects added over HTTP and checked
 * through the queue, the setting saved over HTTP, the scan and describe
 * sweeps through Artisan, every description job through the database queue
 * and llm-client's real request against a stand-in server.
 */
class LimitsTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private const MODEL = 'model-one';

    private ProjectFixtures $fixtures;

    private Carbon $start;

    /** @var array<string, string> each project's README marker => its id */
    private array $markers = [];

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
    public function thirty_pending_projects_take_a_run_of_twenty_and_then_a_run_of_ten(): void
    {
        $ids = $this->pending(30);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        $first = $this->requestedProjects($s);
        $this->assertSame(array_slice($ids, 0, 20), $first, 'exactly 20 requests, the longest waiting first');
        $this->assertSame(20, (int) $this->lane()['run_sent']);
        $this->assertSame('per_run_limit', $this->lane()['run_end_reason'], 'the run ends at its limit');
        foreach (array_slice($ids, 20) as $id) {
            $shown = $this->shownProject($id);
            $this->assertNull($shown['description']);
            $this->assertTrue($shown['summary_pending'], 'held back by the per-run limit: still pending');
            $this->assertSame(['code' => 'waiting', 'message' => self::reasonSentences()['waiting']], $shown['summary_pending_reason']);
        }

        $this->at(2);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame($ids, $this->requestedProjects($s), 'the next run makes the remaining 10');
        $this->assertSame(10, (int) $this->lane()['run_sent']);
        foreach ($ids as $id) {
            $this->assertFalse($this->shownProject($id)['summary_pending']);
        }

        $this->at(3);
        $this->assertSame('nothing', $this->describe());
        $this->assertCount(30, $s->requests(), 'one request per project');
        $this->assertSame(30, DB::table('project_portfolio_description_requests')->count());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function the_daily_limit_holds_until_24_hours_after_the_earliest_counted_request(): void
    {
        config(['project-portfolio.describe_daily_limit' => 25]);
        $ids = $this->pending(30);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(20, $s->requests(), 'the first run makes 20');

        $this->at(2);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(25, $s->requests(), 'the second run makes 5');
        $this->assertSame('daily_limit', $this->lane()['run_end_reason']);
        $this->assertSame(array_slice($ids, 0, 25), $this->requestedProjects($s));

        $this->at(3);
        $this->assertSame('daily_limit', $this->describe());
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued at the daily limit');
        foreach (array_slice($ids, 25) as $id) {
            $shown = $this->shownProject($id);
            $this->assertTrue($shown['summary_pending']);
            $this->assertSame(['code' => 'daily_limit', 'message' => self::reasonSentences()['daily_limit']], $shown['summary_pending_reason']);
        }

        $earliest = Carbon::parse((string) DB::table('project_portfolio_description_requests')->min('counted_at'), 'UTC');
        $this->assertSame($this->minute(1)->addSeconds(30)->toDateTimeString(), $earliest->toDateTimeString(), 'premise: the earliest counted request');

        Carbon::setTestNow($earliest->copy()->addDay()->subSecond());
        $this->assertSame('daily_limit', $this->describeAndWork(), 'still 25 in the last 24 hours');
        $this->assertCount(25, $s->requests());

        Carbon::setTestNow($earliest->copy()->addDay()->addSecond());
        $this->assertSame('queued', $this->describeAndWork(), 'the earliest requests have left the window');
        $this->assertSame($ids, $this->requestedProjects($s), 'the rest are described');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_per_run_limit_of_5_applies_instead_of_20(): void
    {
        config(['project-portfolio.describe_per_run_limit' => 5, 'project-portfolio.describe_daily_limit' => 50]);
        $ids = $this->pending(12);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        foreach ([1 => 5, 2 => 10, 3 => 12] as $minute => $total) {
            $this->at($minute);
            $this->assertSame('queued', $this->describeAndWork());
            $this->assertSame(array_slice($ids, 0, $total), $this->requestedProjects($s), "run {$minute}");
            $this->assertSame(5, (int) $this->lane()['run_budget'], 'the run takes the configured per-run limit');
            $this->assertSame($total === 12 ? 'nothing' : 'per_run_limit', $this->lane()['run_end_reason']);
        }
    }

    #[Test]
    public function a_daily_limit_of_50_applies_instead_of_200(): void
    {
        config(['project-portfolio.describe_per_run_limit' => 5, 'project-portfolio.describe_daily_limit' => 50]);
        $ids = $this->pending(4);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        // 48 requests this node made an hour ago, on projects since removed.
        $this->counted(48, $this->start->copy()->subHour());

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame(array_slice($ids, 0, 2), $this->requestedProjects($s), 'two more reach 50');
        $this->assertSame('daily_limit', $this->lane()['run_end_reason']);

        $this->at(2);
        $this->assertSame('daily_limit', $this->describe());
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
    public function a_limit_of_zero_turns_descriptions_off(string $key): void
    {
        $id = $this->pending(1)[0];
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        config(['project-portfolio.'.$key => 0]);

        $this->at(1);
        $this->assertSame('limits_zero', $this->describe());
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame([], $s->requests(), 'no request');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->count());

        $shown = $this->shownProject($id);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'limits_zero', 'message' => self::reasonSentences()['limits_zero']], $shown['summary_pending_reason']);
    }

    #[Test]
    public function never_described_projects_come_first_then_the_least_recently_tried_then_the_longest_waiting(): void
    {
        config(['project-portfolio.describe_per_run_limit' => 1]);

        // R2 is added first, with nothing to describe yet; R1 a second later.
        $r2Dir = $this->fixtures->plainDir('refresh-two');
        $r2 = $this->addAndCheck($r2Dir);
        Carbon::setTestNow($this->start->copy()->addSecond());
        $r1Dir = $this->fixtures->plainDir('refresh-one');
        file_put_contents($r1Dir.'/README.md', "Marker R1 first.\n");
        $r1 = $this->addAndCheck($r1Dir);
        [$s] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

        // R1 is described first, R2 an hour later: R2 waited longer as a
        // project, R1 waits longer for its refresh.
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        file_put_contents($r2Dir.'/README.md', "Marker R2 first.\n");
        $this->scanAt($this->minute(60), $r2);
        $this->settleNoteStartingPoints();
        $this->at(61);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNotNull($this->projectRow($r1)['description'], 'premise: R1 described');
        $this->assertNotNull($this->projectRow($r2)['description'], 'premise: R2 described');

        // Two never-described projects, N1 a second before N2.
        Carbon::setTestNow($this->minute(120));
        $n1Dir = $this->fixtures->plainDir('never-one');
        file_put_contents($n1Dir.'/README.md', "Marker N1.\n");
        $n1 = $this->addAndCheck($n1Dir);
        Carbon::setTestNow($this->minute(120)->addSecond());
        $n2Dir = $this->fixtures->plainDir('never-two');
        file_put_contents($n2Dir.'/README.md', "Marker N2.\n");
        $n2 = $this->addAndCheck($n2Dir);

        // A day later both READMEs of the described projects change.
        $t = 26 * 60;
        file_put_contents($r1Dir.'/README.md', "Marker R1 second.\n");
        file_put_contents($r2Dir.'/README.md', "Marker R2 second.\n");
        $this->scanAt($this->minute($t), $r1, $r2, $n1, $n2);
        $this->settleNoteStartingPoints();
        $s->script(ModelStandIn::empty(), ModelStandIn::ok());
        $before = count($s->requests());

        // N1 is tried first and its answer is unusable.
        $this->at($t + 1);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNotNull($this->locationRow($n1)['describe_failed_at'], 'premise: N1 failed');

        // After N1's next scan it may be retried, but N2 has not been tried yet.
        $this->scanAt($this->minute($t + 17), $r1, $r2, $n1, $n2);
        foreach ([18, 19, 20, 21] as $offset) {
            $this->at($t + $offset);
            $this->assertSame('queued', $this->describeAndWork());
        }
        $this->at($t + 22);
        $this->assertSame('nothing', $this->describe());

        $this->assertSame(
            ['Marker R1 first.', 'Marker R2 first.', 'Marker N1.', 'Marker N2.', 'Marker N1.', 'Marker R1 second.', 'Marker R2 second.'],
            $this->requestedMarkers($s),
            'never described before refreshes; not yet tried before tried; then the longest waiting'
        );
    }

    #[Test]
    public function a_failed_project_is_not_retried_before_its_next_scan(): void
    {
        $id = $this->pending(1)[0];
        [$s] = $this->chosenStandIn([ModelStandIn::empty(), ModelStandIn::ok('Described at last.')], self::MODEL, [self::MODEL]);

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests());
        $this->assertNotNull($this->locationRow($id)['describe_failed_at'], 'premise: the attempt failed');

        foreach ([2, 5, 10, 15] as $minute) {
            $this->at($minute);
            $this->assertSame('nothing', $this->describeAndWork(), "minute {$minute}: not before its next scan");
        }
        $this->assertCount(1, $s->requests(), 'no retry before the next scan');

        $this->scanAt($this->minute(16), $id);
        $this->at(17);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(2, $s->requests(), 'retried after its next scan');
        $this->assertSame('Described at last.', $this->projectRow($id)['description']);
    }

    #[Test]
    public function a_request_a_spending_ceiling_refused_is_not_counted(): void
    {
        config(['project-portfolio.describe_daily_limit' => 2]);
        $ownerA = $this->makeUser();
        $ownerB = $this->makeUser();
        $a = $this->pending(1, $ownerA)[0];
        [$b1, $b2] = $this->pending(2, $ownerB, 1);
        [$s, $server] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);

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
        $sentBefore = count($s->requests());

        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertNotNull($this->locationRow($a)['describe_failed_at'], 'premise: A\'s project was tried first and refused');
        $this->assertNull($this->projectRow($a)['description']);
        $this->assertNotNull($this->projectRow($b1)['description'], 'B\'s first project is described');
        $this->assertNotNull($this->projectRow($b2)['description'], 'the refused request left room for B\'s second');
        $this->assertCount($sentBefore + 2, $s->requests());
        $this->assertSame(2, DB::table('project_portfolio_description_requests')->count(), 'only the two sent requests are counted');
    }

    #[Test]
    public function attempts_on_an_unreachable_server_are_counted_once_each(): void
    {
        config(['project-portfolio.describe_daily_limit' => 5]);
        $ids = $this->pending(6);
        [$s, $server] = $this->chosenStandIn([], self::MODEL, [self::MODEL]);
        $server->update(['server_url' => ModelStandIn::closedPortUrl()]);

        // Three runs spread past the back-off, each one attempt.
        $this->at(1);
        $this->assertSame('queued', $this->describeAndWork());
        $this->at(2);
        $this->assertSame('backoff', $this->describe());
        foreach ([17, 33] as $minute) {
            $this->scanAt($this->minute($minute), ...$ids);
            $this->assertSame('queued', $this->describeAndWork(), "minute {$minute}: the back-off has passed");
        }
        $this->assertSame(3, DB::table('project_portfolio_description_requests')->count(), 'each unreachable attempt counted once');
        $this->assertSame([], $s->requests(), 'premise: nothing reached the stand-in');

        // The server is back: two more make five that day.
        $server->update(['server_url' => $s->url()]);
        $this->scanAt($this->minute(49), ...$ids);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(2, $s->requests(), 'exactly two descriptions that day');
        $this->assertSame(2, DB::table('project_portfolio_projects')->whereNotNull('description')->count());
        $this->assertSame('daily_limit', $this->lane()['run_end_reason']);

        $this->at(50);
        $this->assertSame('daily_limit', $this->describe());
        $earliest = $this->minute(1)->addSeconds(30);
        $this->assertSame($earliest->toDateTimeString(), Carbon::parse((string) DB::table('project_portfolio_description_requests')->min('counted_at'), 'UTC')->toDateTimeString(), 'premise: the earliest attempt');
        Carbon::setTestNow($earliest->copy()->addDay()->subSecond());
        $this->assertSame('daily_limit', $this->describe(), 'until 24 hours after the earliest attempt');
        Carbon::setTestNow($earliest->copy()->addDay()->addSecond());
        $this->assertSame('queued', $this->describeAndWork(), 'the earliest attempt has left the window');
        $this->assertCount(3, $s->requests());
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /**
     * $count checked plain projects with a README carrying a unique marker,
     * added one second apart (in that order of waiting), owned by $owner
     * or a fresh user each. Returns their ids in the order added.
     *
     * @return list<string>
     */
    private function pending(int $count, ?User $owner = null, int $firstSecond = 0): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            Carbon::setTestNow($this->start->copy()->addSeconds($firstSecond + $i));
            $marker = 'Marker '.Str::random(12).'.';
            $dir = $this->fixtures->plainDir('pending-'.Str::lower(Str::random(10)));
            file_put_contents($dir.'/README.md', $marker."\n");
            $id = $this->addAndCheck($dir, $owner);
            $this->assertNotNull($this->locationRow($id)['material_fingerprint'], 'premise: the check found material');
            $this->markers[$marker] = $id;
            $ids[] = $id;
        }
        Carbon::setTestNow($this->start->copy()->addSeconds($firstSecond + $count));

        return $ids;
    }

    /** The clock at $minutes past the start. */
    private function minute(int $minutes): Carbon
    {
        return $this->start->copy()->addMinutes($minutes);
    }

    /** Half a minute into minute $minutes, as a sweep would run. */
    private function at(int $minutes): void
    {
        Carbon::setTestNow($this->minute($minutes)->addSeconds(30));
    }

    /** @return list<string> the README marker of each request the stand-in received, in order */
    private function requestedMarkers(ModelStandIn $standIn): array
    {
        $markers = [];
        foreach ($standIn->requests() as $request) {
            $this->assertSame(1, preg_match('/Marker [A-Za-z0-9 ]+\./', self::requestText($request), $m), 'each request carries one README marker');
            $markers[] = $m[0];
        }

        return $markers;
    }

    /** @return list<string> the project each request the stand-in received was for, in order */
    private function requestedProjects(ModelStandIn $standIn): array
    {
        return array_map(function (string $marker): string {
            $this->assertArrayHasKey($marker, $this->markers, 'the request is for a known project');

            return $this->markers[$marker];
        }, $this->requestedMarkers($standIn));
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

    /** One answered Test as $user, so $user has spent. */
    private function spendAs(User $user, Server $server): void
    {
        $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => self::MODEL,
        ])->assertStatus(202);
        $this->workQueueOnce();

        $response = $this->actingAs($user)->getJson($this->api('/settings/analysis-model/test'));
        $this->assertSame('succeeded', $response->json('state'), 'premise: the test spent');
        $this->assertSame(1, DB::table('usage_records')->where('user_id', (string) $user->id)->count(), 'premise: A has usage');
    }
}
