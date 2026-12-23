<?php

namespace Tests\RealDatabase;

use ClarionApp\EloquentMultiChainBridge\Commands\NewBlock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatedPayloadsFixture;

/**
 * A node on strict MariaDB applies what a Laravel 11 node published: every
 * payload in replicated-payloads.json inserted, updated and soft deleted
 * through the bridge's real `datastream:new-block` command, projects before
 * the note, and read back through its model (see
 * Tests\Support\ReplicatedPayloadsFixture), on the migrated schema.
 *
 * First, every key a fixture row was set with or published is a column of
 * the migrated table, so no payload relies on a column only the fast
 * suite's hand-declared schema has.
 */
#[Group('real-db')]
class ReplicatedPayloadApplyStrictTest extends RealDatabaseTestCase
{
    use ReplicatedPayloadsFixture;

    /**
     * Payloads strict MariaDB refuses on Laravel 11 (beyond the fast suite's
     * list, which is empty), by fixture row name: none.
     *
     * @var array<string, array{exception: class-string, driver_code: int, driver_message: string, step: string}>
     */
    private const APPLY_REFUSED_ON_MARIADB = [];

    #[Test]
    public function every_fixture_key_is_a_column_of_the_migrated_table(): void
    {
        $this->assertReady();

        foreach ($this->replicatedPayloads()['rows'] as $row) {
            $table = (new $row['model']())->getTable();
            $columns = Schema::getColumnListing($table);
            $this->assertNotEmpty($columns, "premise: {$table} is migrated");
            foreach (['attributes' => array_keys($row['attributes']), 'published' => array_keys($row['published']['tableData']), 'deleted' => array_keys($row['deleted']['tableData'])] as $what => $keys) {
                $this->assertSame([], array_values(array_diff($keys, $columns)), "{$row['name']}: every {$what} key is a column of the migrated {$table}");
            }
        }
    }

    #[Test]
    public function every_laravel_11_payload_applies_and_reads_back_as_published_on_strict_mariadb(): void
    {
        $this->assertReady();
        $this->assertStringContainsString('STRICT_TRANS_TABLES', (string) DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode, 'premise: the session is strict');

        $this->applyEveryReplicatedPayload(self::APPLY_REFUSED_ON_MARIADB);
    }

    protected function applyPayload(string $raw): void
    {
        $block = ['vout' => [['items' => [['data' => bin2hex($raw)]]]]];
        Artisan::registerCommand($this->app->make(NewBlock::class));
        $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]), 'the block applied');

        $decoded = json_decode($raw, true);
        $this->assertNotNull(
            DB::table($decoded['tableName'])->where('id', $decoded['tableData']['id'])->first(),
            "the replicated item {$decoded['tableData']['id']} is present in {$decoded['tableName']}",
        );
    }
}
