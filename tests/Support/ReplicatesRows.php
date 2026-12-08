<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Applies a payload captured by RecordingMultiChain through the real
 * datastream:new-block command (the bridge's replication path), as plaid's
 * PeerViewTest does. A test captures what one node published, then applies
 * the payload on another node to simulate the chain delivering it. After
 * each block it asserts the item the block named is now present in its table
 * (the command found and wrote it).
 */
class ReplicatesRows
{
    public function __construct(
        private TestCase $test,
        private RecordingMultiChain $bridge,
    ) {
    }

    /** Apply the n-th published payload (0-based) and assert its item is now in the database. */
    public function apply(int $n): void
    {
        $this->test->assertArrayHasKey($n, $this->bridge->published, "payload {$n} was published");
        $this->applyRaw($this->bridge->published[$n]['raw']);
    }

    /** Apply every published payload, in publish order. */
    public function applyAll(): void
    {
        foreach ($this->bridge->published as $entry) {
            $this->applyRaw($entry['raw']);
        }
    }

    /** Apply the published payloads of one stream, in publish order. */
    public function applyStream(string $stream): void
    {
        foreach (array_values(array_filter($this->bridge->published, fn (array $p) => $p['stream'] === $stream)) as $entry) {
            $this->applyRaw($entry['raw']);
        }
    }

    /**
     * Apply one payload through the real datastream:new-block command and
     * assert the item it named is now present in its table (the command
     * found and wrote it).
     */
    public function applyRaw(string $raw): void
    {
        $block = ['vout' => [['items' => [['data' => bin2hex($raw)]]]]];
        Artisan::registerCommand(app()->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $this->test->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]), 'the block applied');

        $decoded = json_decode($raw, true);
        $table = (string) ($decoded['tableName'] ?? '');
        $id = $decoded['tableData']['id'] ?? null;
        if ($table !== '' && $id !== null) {
            $this->test->assertNotNull(
                DB::table($table)->where('id', $id)->first(),
                "the replicated item {$id} is present in {$table}"
            );
        }
    }
}
