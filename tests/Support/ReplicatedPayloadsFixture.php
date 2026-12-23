<?php

namespace Tests\Support;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What another node does with the payloads the Laravel 11 line published
 * (tests/Fixtures/upgrade/replicated-payloads.json): each one applied
 * through the bridge's real `datastream:new-block` command, then read back
 * through its model.
 *
 * Per fixture row, in the fixture's order (projects before the note):
 *
 * 1. the row is absent, and the published payload inserts it;
 * 2. the row is present, and the same payload with one column changed (as
 *    a later save on another node publishes it) updates it;
 * 3. the soft delete's payload marks it removed.
 *
 * After each step the row, read through its model with removed rows
 * included, serialises every key the payload carried exactly as the
 * payload carried it (the form the bridge publishes), its datetimes read
 * as the payload's UTC times, `languages` as the list that was set, and
 * every column the payload did not carry as its empty default.
 *
 * A payload the bridge refuses is named in the using class's refusal list
 * with its exception class, driver error code and driver message; the
 * whole message is then compared with each framework line's own shape,
 * computed from the connection's configuration, and nothing may have been
 * written. A refusal not in the list fails.
 *
 * The using class implements applyPayload(), which hands one payload to
 * `datastream:new-block` on its own connection.
 */
trait ReplicatedPayloadsFixture
{
    /** The column each model's update step changes, and the value it is changed to. */
    private static array $replicatedChange = [
        'project_portfolio_projects'     => ['name', 'Renamed on another node'],
        'project_portfolio_change_notes' => ['text', 'Edited on another node.'],
    ];

    /** Apply one published payload (its JSON text) through `datastream:new-block`. */
    abstract protected function applyPayload(string $raw): void;

    /** @return array<string, mixed> the decoded fixture */
    protected function replicatedPayloads(): array
    {
        return UpgradeFixtures::load('replicated-payloads.json');
    }

    /**
     * The models in src/Models that use the bridge trait, sorted. The path
     * is derived from this file's location.
     *
     * @return list<class-string>
     */
    protected static function bridgedModelsByReflection(): array
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 2).'/src/Models/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\ProjectPortfolio\\Models\\'.basename($file, '.php');
            if (in_array(EloquentMultiChainBridge::class, class_uses_recursive($class), true)) {
                $found[] = $class;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * Every fixture row inserted, updated and soft deleted from its payloads,
     * and read back after each step.
     *
     * @param array<string, array{exception: class-string, driver_code: int, driver_message: string, step: string}> $refused
     *        rows the bridge refuses today, by fixture row name
     */
    protected function applyEveryReplicatedPayload(array $refused): void
    {
        $fixture = $this->replicatedPayloads();
        $rows = $fixture['rows'];
        $this->assertNotEmpty($rows, 'premise: the fixture holds rows');

        $models = array_values(array_unique(array_column($rows, 'model')));
        sort($models);
        $this->assertSame(self::bridgedModelsByReflection(), $models, 'every bridged model has fixture rows, and every row is of a bridged model');
        $order = array_map(static fn (array $row): string => $row['model'], $rows);
        $firstNote = array_search(\ClarionApp\ProjectPortfolio\Models\ChangeNote::class, $order, true);
        $lastProject = max(array_keys($order, \ClarionApp\ProjectPortfolio\Models\Project::class, true));
        $this->assertGreaterThan($lastProject, $firstNote, 'premise: projects are applied before the note');

        $this->assertSame([], array_values(array_diff(array_keys($refused), array_column($rows, 'name'))), 'every refusal names a fixture row');

        foreach ($rows as $row) {
            $this->applyRow($row, $refused[$row['name']] ?? null);
        }
    }

    /** @param array{exception: class-string, driver_code: int, driver_message: string, step: string}|null $refusal */
    private function applyRow(array $row, ?array $refusal): void
    {
        $name = $row['name'];
        $class = $row['model'];
        $table = (new $class())->getTable();
        $id = $row['attributes']['id'];
        $published = $row['published'];
        $deleted = $row['deleted'];

        $this->assertSame($table, $published['tableName'], "premise: {$name} was published for its model's table");
        $this->assertSame($table, $deleted['tableName'], "premise: {$name}'s soft delete was published for its model's table");
        $this->assertSame($published['tableData'], self::sortedKeys(json_decode($published['raw'], true)['tableData']), "premise: {$name}'s raw payload decodes to the recorded tableData");
        $this->assertNull($class::withTrashed()->find($id), "premise: {$name} is absent before its payload is applied");

        // 1. Insert.
        if ($this->appliedOrRefused($row, 'insert', $published['raw'], $refusal, $table, $id)) {
            return;
        }
        $this->assertReadBack($row, $published['raw'], 'insert', trashed: false);

        // 2. Update: the same payload with one column changed.
        [$column, $value] = self::$replicatedChange[$table];
        $changed = json_decode($published['raw'], true);
        $this->assertArrayHasKey($column, $changed['tableData'], "premise: {$name}'s payload carries {$column}");
        $this->assertNotSame($value, $changed['tableData'][$column], "premise: {$name}'s {$column} is changed");
        $changed['tableData'][$column] = $value;
        $changedRaw = json_encode($changed);
        if ($this->appliedOrRefused($row, 'update', $changedRaw, $refusal, $table, $id)) {
            return;
        }
        $this->assertReadBack($row, $changedRaw, 'update', trashed: false);
        $this->assertSame($value, $class::withTrashed()->find($id)->toArray()[$column], "{$name}: the update changed {$column}");

        // 3. Soft delete.
        if ($this->appliedOrRefused($row, 'soft delete', $deleted['raw'], $refusal, $table, $id)) {
            return;
        }
        $this->assertReadBack($row, $deleted['raw'], 'soft delete', trashed: true);
    }

    /**
     * Applies $raw. Returns false when it applied (and no refusal was
     * expected at this step); true when the expected refusal happened.
     *
     * @param array{exception: class-string, driver_code: int, driver_message: string, step: string}|null $refusal
     */
    private function appliedOrRefused(array $row, string $step, string $raw, ?array $refusal, string $table, string $id): bool
    {
        $before = DB::table($table)->where('id', $id)->first();

        try {
            $this->applyPayload($raw);
        } catch (Throwable $e) {
            if ($refusal === null || $refusal['step'] !== $step) {
                $this->fail("{$row['name']}: the bridge refused the {$step} payload, which is in no refusal list: ".get_class($e).': '.$e->getMessage());
            }
            $this->assertSame($refusal['exception'], get_class($e), "{$row['name']}: the {$step} is refused with the same exception class");
            if ($e instanceof QueryException) {
                $this->assertSame($refusal['driver_code'], (int) ($e->errorInfo[1] ?? 0), "{$row['name']}: the same driver error");
                $this->assertStringStartsWith(
                    $refusal['driver_message'].self::queryExceptionDetails(),
                    $e->getMessage(),
                    "{$row['name']}: the {$step} refusal reads as this line's message for the driver's error",
                );
            } else {
                $this->assertStringStartsWith($refusal['driver_message'], $e->getMessage(), "{$row['name']}: the same refusal message");
            }
            $this->assertEquals($before, DB::table($table)->where('id', $id)->first(), "{$row['name']}: the refused {$step} wrote nothing");

            return true;
        }

        $this->assertFalse($refusal !== null && $refusal['step'] === $step, "{$row['name']}: the {$step} was expected to be refused, as it is on Laravel 11, but it applied");

        return false;
    }

    /**
     * The row read back through its model equals what $raw carried.
     */
    private function assertReadBack(array $row, string $raw, string $step, bool $trashed): void
    {
        $name = $row['name'];
        $class = $row['model'];
        $sent = json_decode($raw, true)['tableData'];

        /** @var Model|null $model */
        $model = $class::withTrashed()->find($row['attributes']['id']);
        $this->assertNotNull($model, "{$name}: the row is present after the {$step}");
        $this->assertSame($trashed, $model->trashed(), "{$name}: after the {$step} the row is ".($trashed ? '' : 'not ').'removed');

        $readBack = $model->toArray();
        $this->assertSame(
            self::canonicalJson(self::sortedKeys($sent)),
            self::canonicalJson(self::sortedKeys(array_intersect_key($readBack, $sent))),
            "{$name}: after the {$step}, every key the payload carried reads back as it was published",
        );

        $unsent = array_diff_key($readBack, $sent);
        foreach ($unsent as $key => $value) {
            $this->assertContains($value, [null, false], "{$name}: after the {$step}, {$key}, which the payload did not carry, holds its empty default");
        }

        foreach ($row['datetime_attributes'] as $key) {
            if (! array_key_exists($key, $sent)) {
                continue;
            }
            $this->assertSame(
                $sent[$key],
                $model->getAttribute($key)?->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'),
                "{$name}: after the {$step}, {$key} reads as the published UTC time",
            );
        }
        foreach (['created_at', 'updated_at', 'deleted_at'] as $key) {
            if (array_key_exists($key, $sent)) {
                $this->assertSame($sent[$key], $model->getAttribute($key)?->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'), "{$name}: after the {$step}, {$key} reads as published");
            }
        }

        if (array_key_exists('languages', $row['attributes'])) {
            $this->assertSame($row['attributes']['languages'], $model->getAttribute('languages'), "{$name}: after the {$step}, languages reads as the list that was set");
        }
    }

    /**
     * What a QueryException's message carries between the driver's message
     * and the SQL, on this framework line, for the default connection:
     * Laravel 11 names the connection only; Laravel 13 adds the host and
     * port (or socket) and the database, sqlite the database only.
     */
    protected static function queryExceptionDetails(): string
    {
        $name = DB::connection()->getName();
        $config = DB::connection()->getConfig();
        $driver = DB::connection()->getDriverName();

        $details = match ((int) explode('.', Application::VERSION)[0]) {
            11 => '',
            13 => (function () use ($config, $driver): string {
                $segments = [];
                if ($driver !== 'sqlite') {
                    if (! empty($config['unix_socket'])) {
                        $segments[] = 'Socket: '.$config['unix_socket'];
                    } else {
                        $host = $config['host'] ?? '';
                        $segments[] = 'Host: '.(is_array($host) ? implode(', ', $host) : $host);
                        $segments[] = 'Port: '.($config['port'] ?? '');
                    }
                }
                $segments[] = 'Database: '.($config['database'] ?? '');

                return ', '.implode(', ', $segments);
            })(),
        };

        return ' (Connection: '.$name.$details.', SQL: ';
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortedKeys(...), $value);
    }

    private static function canonicalJson(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
