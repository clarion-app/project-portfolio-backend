<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;

/**
 * The describe sweep's ledger prune over a group of rows with the same
 * `counted_at`, on strict MariaDB, where the `(node_id, counted_at)` index
 * ends in the primary key and so hands equal keys over in id order.
 *
 * The harness connects with the `mysql` driver (as the host does), so the
 * id column is `char(36)` and ids compare as text. COMB ids then compare by
 * their time prefix: a batch over rows captured on Laravel 11 beside rows
 * made now takes the Laravel 11 rows first and leaves the newest. Version 7
 * ids sort as text before every COMB id made today, so a node storing them
 * would have a batch take its own new rows first and leave the older
 * line's rows: the version 7 data set shows that difference, which keeping
 * COMB ids prevents.
 *
 * Driven through `project-portfolio:describe` with no model chosen and no
 * project, so the prune is all the sweep does.
 */
#[Group('real-db')]
class LedgerPruneTieRealDbTest extends RealDatabaseTestCase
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

    /** @return array<string, array{0: string}> the second group's ids (the first is always the Laravel 11 COMB ids) */
    public static function dataSets(): array
    {
        return [
            'mixed: Laravel 11 ids beside ids made now' => ['made-now'],
            'Laravel 11 ids beside version 7 ids'       => ['fixture-v7'],
        ];
    }

    #[Test]
    #[DataProvider('dataSets')]
    public function a_tied_group_is_pruned_in_the_engines_id_order(string $second): void
    {
        $this->assertReady();

        $tiedAt = Carbon::now('UTC')->subHours(49);
        $comb = $this->insertGroup('fixture-comb', $tiedAt);
        $other = $this->insertGroup($second, $tiedAt);
        $all = array_merge($comb, $other);
        $this->assertCount(2 * self::GROUP, array_unique($all), 'premise: 600 tied rows');
        $young = $this->insertOthers(self::NODE_A, Carbon::now('UTC')->subHours(47), 10);
        $otherNode = $this->insertOthers(self::NODE_B, $tiedAt, 5);
        $untouched = array_merge($young, $otherNode);

        $type = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', self::TABLE)
            ->where('COLUMN_NAME', 'id')
            ->value('COLUMN_TYPE');
        $this->assertSame('char(36)', $type, 'premise: the id column holds ids as text');

        $engineOrder = DB::table(self::TABLE)
            ->where('node_id', self::NODE_A)
            ->where('counted_at', '<', Carbon::now('UTC')->subHours(48))
            ->orderBy('counted_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $this->assertEqualsCanonicalizing($all, $engineOrder, 'premise: the engine\'s order is over the 600 tied rows');
        $firstBatch = array_slice($engineOrder, 0, 500);
        if ($second === 'fixture-v7') {
            $this->assertSame([], array_diff($other, $firstBatch), 'premise: every version 7 id is within the engine\'s first 500');
        }

        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, self::TABLE) && str_contains(strtolower($query->sql), 'limit')) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });
        $this->sweep();
        $this->assertCount(1, $statements, 'premise: the prune read its batch once');
        $captured = $statements[0];

        $plan = array_map(static fn ($row) => (array) $row, DB::select('EXPLAIN '.$captured[0], $captured[1]));
        $this->assertCount(1, $plan, 'premise: one table read; plan: '.json_encode($plan));
        $this->assertSame(self::INDEX, $plan[0]['key'] ?? null, 'premise: the prune reads through the (node_id, counted_at) index; plan: '.json_encode($plan));
        $this->assertStringNotContainsString('Using filesort', (string) ($plan[0]['Extra'] ?? ''), 'premise: the index gives the order, no sort; plan: '.json_encode($plan));

        $left = $this->left($all);
        $this->assertCount(100, $left, 'run 1 deletes exactly 500 of the 600');
        $this->assertEqualsCanonicalizing(array_slice($engineOrder, 500), $left, 'run 1 deletes the engine\'s first 500');
        $this->assertSame($untouched, $this->left($untouched), 'run 1 deletes none of the younger or other-node rows');

        $leftComb = array_values(array_intersect($left, $comb));
        if ($second === 'made-now') {
            $this->assertSame([], $leftComb, 'the rows left are all rows made now: the Laravel 11 rows, older by their ids\' time, went first');
        } else {
            $this->assertSame($left, $leftComb, 'the rows left are all Laravel 11 rows: every version 7 row went first');
        }

        $this->sweep();
        $this->assertSame([], $this->left($all), 'run 2 deletes the remaining 100');
        $this->assertSame($untouched, $this->left($untouched), 'run 2 deletes none of the others');
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('project-portfolio:describe'));
        $this->assertSame('no_model', trim(Artisan::output()), 'premise: nothing but the prune acts');
    }

    /** @return list<string> the ids of 300 tied rows of node A, in insertion order */
    private function insertGroup(string $kind, Carbon $at): array
    {
        if ($kind === 'made-now') {
            return $this->insertOthers(self::NODE_A, $at, self::GROUP);
        }

        $fixture = UpgradeFixtures::load('legacy-ids.json');
        $ids = $kind === 'fixture-comb' ? $fixture['comb']['ids'] : $fixture['uuid7']['ids'];
        $this->assertCount(self::GROUP, $ids, "premise: {$kind} holds 300 ids");
        foreach ($ids as $id) {
            DB::table(self::TABLE)->insert(['id' => $id] + $this->attributes(self::NODE_A, $at) + ['created_at' => Carbon::now('UTC')]);
        }

        return $ids;
    }

    /** @return list<string> the ids of $count rows of $nodeId counted at $at, created through the model */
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
