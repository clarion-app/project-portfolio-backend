<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The first run after the feature is installed: existing git projects,
 * their rows at the migration's defaults, get their first pull times
 * spread over the first interval by the project id (not all due at
 * once); no sweep has more than `pull_in_flight` pulls queued or running;
 * the longest waiting go first; and, driven minute by minute, every
 * project is pulled exactly once within the interval and a few minutes.
 * At most 500 rows are seeded per sweep.
 */
class RolloutTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const PROJECTS = 30;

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

    #[Test]
    public function thirty_existing_projects_are_spread_bounded_and_each_pulled_once_within_the_interval(): void
    {
        $inFlight = 6;
        $this->assertSame($inFlight, (int) config('project-portfolio.pull_in_flight'), 'premise: the default in-flight bound');
        $bare = $this->repos->bareRemote();
        $ids = [];
        $dirs = [];
        for ($i = 1; $i <= self::PROJECTS; $i++) {
            $dirs[$i] = $this->repos->clone($bare, 'p'.$i);
            $ids[$i] = $this->addPullRepo($this->repos, $dirs[$i]);
        }
        $new = $this->repos->pushCommits($this->repos->pusher($bare), 1);

        foreach ($ids as $id) {
            $this->assertSame($this->migrationDefaults(), $this->nonKeyPullColumns($id), 'premise: the row is as the migration leaves it');
        }

        // The first sweep seeds; it does not make them all due.
        $t0 = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($t0);
        $this->pullSweep();
        $seeded = [];
        foreach ($ids as $id) {
            $expected = $t0->copy()->addSeconds(crc32($id) % 3600);
            $this->assertSame($expected->toDateTimeString(), Carbon::parse($this->pullColumns($id)['pull_next_at'])->toDateTimeString(), 'seeded by the project id within the interval');
            $seeded[$id] = $expected->getTimestamp();
        }
        $dueAtOnce = count(array_filter($seeded, static fn (int $ts): bool => $ts <= $t0->getTimestamp()));
        $this->assertSame($dueAtOnce, $this->queuedPullJobs(), 'only the rows seeded at the current second are queued');
        $this->assertLessThan(self::PROJECTS, $dueAtOnce, 'not all due at once');
        $this->assertGreaterThan(1800, max($seeded) - min($seeded), 'spread over the interval');
        $this->workUntilEmpty();
        $worked = $dueAtOnce;

        // When ten or more are due at one sweep, only `pull_in_flight` are
        // queued: the longest waiting.
        $order = $seeded;
        asort($order);
        $burst = Carbon::createFromTimestamp(array_values($order)[9], 'UTC');
        Carbon::setTestNow($burst);
        $this->pullSweep();
        $waiting = array_filter($order, static fn (int $ts, string $id): bool => $ts <= $burst->getTimestamp() && DB::table('project_portfolio_locations')->where('project_id', $id)->value('pull_result') === null, ARRAY_FILTER_USE_BOTH);
        $this->assertGreaterThan($inFlight, count($waiting), 'premise: more are due than may be in flight');
        $this->assertSame(array_slice(array_keys($waiting), 0, $inFlight), $this->queuedProjectIds($order), 'the longest waiting are queued, no more than the in-flight bound');
        $this->pullSweep();
        $this->assertSame($inFlight, $this->inFlightNow(), 'a second sweep adds nothing while the bound is reached');
        $worked += $this->workUntilEmpty();

        // Then minute by minute to the end of the interval and a few minutes.
        for ($t = $burst->copy()->addMinute(); $t->lessThanOrEqualTo($t0->copy()->addMinutes(65)); $t = $t->copy()->addMinute()) {
            Carbon::setTestNow($t);
            $this->pullSweep();
            $this->assertLessThanOrEqual($inFlight, $this->inFlightNow(), 'at most the in-flight bound queued or running (at '.$t->toDateTimeString().')');
            $worked += $this->workUntilEmpty();
        }

        $this->assertSame(self::PROJECTS, $worked, 'one pull job per project');
        foreach ($ids as $i => $id) {
            $pull = $this->pullColumns($id);
            $this->assertSame('pulled', $pull['pull_result'], "project {$i} was pulled");
            $this->assertSame($new, $this->repos->head($dirs[$i]));
            $started = Carbon::parse($pull['pull_started_at'], 'UTC');
            $this->assertGreaterThanOrEqual($seeded[$id], $started->getTimestamp(), 'not before its seeded time');
        }
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function at_most_500_rows_are_seeded_per_sweep(): void
    {
        $user = $this->makeUser();
        $now = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($now);
        $projects = [];
        $locations = [];
        for ($i = 0; $i < 501; $i++) {
            $id = (string) Str::uuid();
            $path = '/srv/code/plain-'.$i;
            $projects[] = [
                'id'             => $id,
                'user_id'        => $user->id,
                'node_id'        => self::NODE_A,
                'location_key'   => (string) Str::uuid(),
                'holder_epoch'   => 1,
                'name'           => 'plain-'.$i,
                'directory_name' => 'plain-'.$i,
                'kind'           => 'plain',
                'first_seen_at'  => $now,
            ];
            $locations[] = [
                'node_id'       => self::NODE_A,
                'project_id'    => $id,
                'holder_epoch'  => 1,
                'path'          => $path,
                'path_hash'     => hash('sha256', $path),
                'next_check_at' => $now->copy()->addDay(),
            ];
        }
        foreach (array_chunk($projects, 50) as $chunk) {
            DB::table('project_portfolio_projects')->insert($chunk);
        }
        foreach (array_chunk($locations, 50) as $chunk) {
            DB::table('project_portfolio_locations')->insert($chunk);
        }
        $unseeded = static fn (): int => DB::table('project_portfolio_locations')->whereNull('pull_next_at')->count();
        $this->assertSame(501, $unseeded(), 'premise: 501 rows at the migration default');

        $this->pullSweep();
        $this->assertSame(1, $unseeded(), 'one sweep seeds 500');
        $this->pullSweep();
        $this->assertSame(0, $unseeded(), 'the next sweep seeds the rest');

        $times = DB::table('project_portfolio_locations')->pluck('pull_next_at')->map(static fn ($t): int => Carbon::parse($t, 'UTC')->getTimestamp());
        $this->assertGreaterThanOrEqual($now->getTimestamp(), $times->min());
        $this->assertLessThan($now->getTimestamp() + 3600, $times->max(), 'within the interval');
        $this->assertSame(0, DB::table('jobs')->count(), 'plain rows are never queued');
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> the pull columns' migration defaults */
    private function migrationDefaults(): array
    {
        $defaults = array_fill_keys(self::pullColumnNames(), null);
        $defaults['pull_enabled'] = 1;
        $defaults['pull_failures'] = 0;

        return $defaults;
    }

    /** @return array<string, mixed> the pull columns of $id's row, the booleans and counts as integers */
    private function nonKeyPullColumns(string $id): array
    {
        $columns = $this->pullColumns($id);
        $columns['pull_enabled'] = (int) $columns['pull_enabled'];
        $columns['pull_failures'] = (int) $columns['pull_failures'];

        return $columns;
    }

    /**
     * The ids with a queued token, in the order of $order (id => seeded time).
     *
     * @param array<string, int> $order
     * @return list<string>
     */
    private function queuedProjectIds(array $order): array
    {
        $queued = DB::table('project_portfolio_locations')->whereNotNull('pull_queued_token')->pluck('project_id')->map(static fn ($id): string => (string) $id)->all();
        $this->assertSame(count($queued), $this->queuedPullJobs(), 'one job per token');

        return array_values(array_filter(array_keys($order), static fn (string $id): bool => in_array($id, $queued, true)));
    }

    /** Rows queued or holding a live lease. */
    private function inFlightNow(): int
    {
        $now = Carbon::now('UTC');

        return DB::table('project_portfolio_locations')
            ->where(static fn ($q) => $q->whereNotNull('pull_queued_token')->orWhere('pull_until', '>=', $now))
            ->count();
    }
}
