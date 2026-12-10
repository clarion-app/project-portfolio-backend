<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The pull state in the Project resource costs no query: for the same
 * list size, `GET /projects` makes as many queries with every row in a
 * pull state (interrupted, backing off, queued, pulling, diverged, pulled)
 * as with every pull column at its migration default. Lists of different
 * sizes are not compared with each other: the resource's one location read
 * per project predates this feature.
 *
 * The states are written to the rows directly: this test measures the
 * read path only, and each state's own path has its own test.
 */
class PullQueryCountTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    /** @return array<string, array{0: list<string>}> */
    public static function lists(): array
    {
        return [
            'two projects' => [['interrupted', 'backing_off']],
            'six projects' => [['interrupted', 'backing_off', 'queued', 'pulling', 'diverged', 'pulled']],
        ];
    }

    #[DataProvider('lists')]
    #[Test]
    public function the_pull_state_adds_no_query_to_the_project_list(array $states): void
    {
        $now = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($now);
        $owner = $this->makeUser();
        $bare = $this->repos->bareRemote();
        $ids = [];
        foreach ($states as $i => $state) {
            $ids[$state] = $this->addPullRepo($this->repos, $this->repos->clone($bare, 'p'.$i), $owner);
        }

        [$atDefaults, $listed] = $this->countedList($owner);
        foreach ($ids as $id) {
            $this->assertSame('never', $listed[$id]['pull']['state'] ?? null, 'premise: every row at its migration default');
        }

        foreach ($ids as $state => $id) {
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->update($this->columnsFor($state, $now));
        }

        [$withState, $listed] = $this->countedList($owner);
        foreach ($ids as $state => $id) {
            $pull = $listed[$id]['pull'];
            $this->assertSame(self::shownState($state), $pull['state'], "the {$state} row shows its state");
            $this->assertSame($state === 'backing_off', $pull['backing_off']);
            $this->assertSame($state === 'diverged', $listed[$id]['git']['diverged']);
        }

        $this->assertSame($atDefaults, $withState, 'the same number of queries with every row in a pull state as with none');
    }

    // ------------------------------------------------------------------

    /**
     * GET /projects as $owner, counting the queries it makes. Returns the
     * count and the listed projects by id.
     *
     * @return array{0: int, 1: array<string, array<string, mixed>>}
     */
    private function countedList(User $owner): array
    {
        $count = 0;
        $counting = true;
        DB::listen(static function () use (&$count, &$counting): void {
            if ($counting) {
                $count++;
            }
        });
        $response = $this->actingAs($owner)->getJson($this->api('/projects'));
        $counting = false;
        $response->assertStatus(200);

        $byId = [];
        foreach ($response->json('data') as $project) {
            $byId[$project['id']] = $project;
        }

        return [$count, $byId];
    }

    private static function shownState(string $state): string
    {
        return match ($state) {
            'backing_off' => 'failed',
            default       => $state,
        };
    }

    /** @return array<string, mixed> the pull columns of a row in $state at $now */
    private function columnsFor(string $state, Carbon $now): array
    {
        $oid = static fn (string $c): string => str_repeat($c, 40);

        return match ($state) {
            'interrupted' => [
                'pull_result'         => 'interrupted',
                'pull_message'        => self::pullSentence('interrupted'),
                'pull_result_at'      => $now->copy()->subMinutes(10),
                'pull_started_at'     => $now->copy()->subMinutes(11),
                'pull_next_at'        => $now->copy()->addMinutes(49),
                'pull_interrupted_at' => $now->copy()->subMinutes(10),
                'pull_update_from'    => $oid('a'),
                'pull_update_to'      => $oid('b'),
            ],
            'backing_off' => [
                'pull_result'     => 'unreachable',
                'pull_message'    => self::pullSentence('unreachable'),
                'pull_result_at'  => $now->copy()->subMinutes(5),
                'pull_started_at' => $now->copy()->subMinutes(5),
                'pull_failures'   => 2,
                'pull_next_at'    => $now->copy()->addMinutes(115),
            ],
            'queued' => [
                'pull_requested_at' => $now,
                'pull_queued_token' => (string) Str::uuid(),
                'pull_queued_at'    => $now,
                'pull_next_at'      => $now->copy()->addMinutes(30),
            ],
            'pulling' => [
                'pull_attempt_id' => (string) Str::uuid(),
                'pull_started_at' => $now,
                'pull_until'      => $now->copy()->addSeconds(120),
                'pull_phase'      => 'checking',
                'pull_next_at'    => $now->copy()->addMinutes(60),
            ],
            'diverged' => [
                'pull_result'     => 'diverged',
                'pull_message'    => self::pullSentence('diverged', ['n' => 2, 'm' => 1]),
                'pull_result_at'  => $now->copy()->subMinutes(3),
                'pull_started_at' => $now->copy()->subMinutes(3),
                'pull_ahead'      => 1,
                'pull_behind'     => 2,
                'pull_fetched_at' => $now->copy()->subMinutes(3),
                'pull_next_at'    => $now->copy()->addMinutes(57),
            ],
            'pulled' => [
                'pull_result'     => 'pulled',
                'pull_message'    => self::pullSentence('pulled', ['n' => 2]),
                'pull_result_at'  => $now->copy()->subMinutes(1),
                'pull_started_at' => $now->copy()->subMinutes(1),
                'pull_commits'    => 2,
                'pull_ahead'      => 0,
                'pull_behind'     => 0,
                'pull_fetched_at' => $now->copy()->subMinutes(1),
                'pull_next_at'    => $now->copy()->addMinutes(59),
            ],
        };
    }
}
