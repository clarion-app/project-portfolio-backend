<?php

namespace Tests\Feature\Upgrade;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * The describe sweep's ledger prune over a group of rows with the same
 * `counted_at`, made by both id generators, on SQLite.
 *
 * The sweep deletes this node's ledger rows older than 48 hours, oldest
 * first, at most 500 per run, with no tie-break inside one `counted_at`.
 * On SQLite the `(node_id, counted_at)` index hands equal keys over in
 * rowid order, which is insertion order here, so the rows a batch takes do
 * not depend on the ids: ids captured on Laravel 11 (COMB), ids made now,
 * and version 7 ids (what a later-line node without an ordered generator
 * would store) are pruned alike. The order-dependent half is the
 * real-engine test.
 *
 * Driven through `project-portfolio:describe` with no model chosen and no
 * project, so the prune is all the sweep does.
 */
class LedgerPruneTieTest extends TestCase
{
    private const TABLE = 'project_portfolio_description_requests';

    private const INDEX = 'project_portfolio_description_requests_node_id_counted_at_index';

    private const GROUP = 300;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string}> the first 300 rows' ids and the next 300's */
    public static function dataSets(): array
    {
        return [
            'mixed: Laravel 11 ids then ids made now' => ['fixture-comb', 'made-now'],
            'all made now'                            => ['made-now', 'made-now'],
            'Laravel 11 ids then version 7 ids'       => ['fixture-comb', 'fixture-v7'],
        ];
    }

    #[Test]
    #[DataProvider('dataSets')]
    public function a_tied_group_is_pruned_500_then_100_in_insertion_order_whatever_its_ids(string $first, string $second): void
    {
        $tiedAt = Carbon::now('UTC')->subHours(49);
        $order = array_merge($this->insertGroup($first, $tiedAt), $this->insertGroup($second, $tiedAt));
        $this->assertCount(2 * self::GROUP, array_unique($order), 'premise: 600 tied rows');

        $young = $this->insertOthers(self::NODE_A, Carbon::now('UTC')->subHours(47), 10);
        $otherNode = $this->insertOthers(self::NODE_B, $tiedAt, 5);
        $recent = $this->insertOthers(self::NODE_A, Carbon::now('UTC')->subHours(23), 3);
        $untouched = array_merge($young, $otherNode, $recent);

        if ($second === 'fixture-v7') {
            $byId = DB::table(self::TABLE)->whereIn('id', $order)->orderBy('id')->pluck('id')->all();
            $this->assertEqualsCanonicalizing(array_slice($order, self::GROUP), array_slice($byId, 0, self::GROUP), 'premise: every version 7 id sorts before every Laravel 11 id as text');
        }

        $this->assertSame(3, DescriptionRequest::countedInLastDay(self::NODE_A, Carbon::now('UTC')), 'premise: the daily count sees the 3 recent rows only');

        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, self::TABLE) && str_contains(strtolower($query->sql), 'limit')) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });
        $this->sweep();
        $this->assertCount(1, $statements, 'premise: the prune read its batch once');
        $captured = $statements[0];
        $statements = [];

        $plan = array_map(static fn ($row) => (string) $row->detail, DB::select('EXPLAIN QUERY PLAN '.$captured[0], $captured[1]));
        $this->assertNotEmpty(array_filter($plan, static fn (string $d): bool => str_contains($d, 'USING INDEX '.self::INDEX)), 'premise: the prune reads through the (node_id, counted_at) index; plan: '.implode(' | ', $plan));
        $this->assertEmpty(array_filter($plan, static fn (string $d): bool => str_contains($d, 'USE TEMP B-TREE FOR ORDER BY')), 'premise: the index gives the order, no sort; plan: '.implode(' | ', $plan));

        $left = $this->left($order);
        $this->assertCount(100, $left, 'run 1 deletes exactly 500 of the 600');
        $this->assertSame(array_slice($order, 500), $left, 'run 1 deletes the first 500 in insertion order');
        $this->assertSame($untouched, $this->left($untouched), 'run 1 deletes none of the younger, other-node or recent rows');

        $this->sweep();
        $this->assertSame([], $this->left($order), 'run 2 deletes the remaining 100');
        $this->assertSame($untouched, $this->left($untouched), 'run 2 deletes none of the others');

        $this->sweep();
        $this->assertSame($untouched, $this->left($untouched), 'run 3 deletes nothing');
        $this->assertSame(count($untouched), DB::table(self::TABLE)->count(), 'run 3 deletes nothing');

        $this->assertSame(3, DescriptionRequest::countedInLastDay(self::NODE_A, Carbon::now('UTC')), 'the daily count is unchanged');
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the sweeps queued nothing');
        foreach (DB::table('project_portfolio_describe_lanes')->get() as $lane) {
            $this->assertNull($lane->run_id, 'premise: no run was started');
            $this->assertNull($lane->queued_token, 'premise: nothing was queued on the lane');
            $this->assertNull($lane->attempt_id, 'premise: no attempt was made');
        }
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('project-portfolio:describe'));
        $this->assertSame('no_model', trim(Artisan::output()), 'premise: nothing but the prune acts');
    }

    /**
     * 300 tied rows of node A at $at: inserted with the ids captured on
     * Laravel 11 (`fixture-comb`, `fixture-v7`), or created through the model
     * with no id (`made-now`). Returns their ids in insertion order.
     *
     * @return list<string>
     */
    private function insertGroup(string $kind, Carbon $at): array
    {
        if ($kind === 'made-now') {
            $ids = [];
            for ($i = 0; $i < self::GROUP; $i++) {
                $ids[] = (string) DescriptionRequest::query()->create($this->attributes(self::NODE_A, $at))->id;
            }

            return $ids;
        }

        $fixture = UpgradeFixtures::load('legacy-ids.json');
        $ids = $kind === 'fixture-comb' ? $fixture['comb']['ids'] : $fixture['uuid7']['ids'];
        $this->assertCount(self::GROUP, $ids, "premise: {$kind} holds 300 ids");
        foreach ($ids as $id) {
            DB::table(self::TABLE)->insert(['id' => $id] + $this->attributes(self::NODE_A, $at) + ['created_at' => Carbon::now('UTC')]);
        }

        return $ids;
    }

    /** @return list<string> the ids of $count rows of $nodeId counted at $at, made now */
    private function insertOthers(string $nodeId, Carbon $at, int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (string) DescriptionRequest::query()->create($this->attributes($nodeId, $at))->id;
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function attributes(string $nodeId, Carbon $at): array
    {
        return [
            'node_id'    => $nodeId,
            'attempt_id' => (string) Str::uuid(),
            'project_id' => (string) Str::uuid(),
            'user_id'    => (string) Str::uuid(),
            'counted_at' => $at->copy(),
        ];
    }

    /**
     * @param list<string> $ids
     * @return list<string> those of $ids still stored, in the order given
     */
    private function left(array $ids): array
    {
        $stored = DB::table(self::TABLE)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();

        return array_values(array_filter($ids, static fn (string $id): bool => in_array($id, $stored, true)));
    }
}
