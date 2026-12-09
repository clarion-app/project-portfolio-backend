<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\RecordingMultiChain;
use Tests\Support\QuietNotes;

/**
 * The description fences on MariaDB, with the job in a forked worker whose
 * request the stand-in holds on a FIFO while the parent acts:
 *
 * - the project removed over HTTP during the request: nothing is stored,
 *   and nothing is published after the deletion;
 * - a move to another node applied through `datastream:new-block` during
 *   the request: the old node's answer is discarded;
 * - two nodes whose rows both hold the project (one by the record, one by
 *   a stronger claim the record has not caught up with) both claim it
 *   after a README change and ask at the same time, each from its own
 *   lane; both answers are released together while the parent holds the
 *   project row, so both writers reach it before either has written, and
 *   exactly one new description is stored and published (the project row
 *   lock and the description-time fence).
 *
 * Each forked worker publishes to a file (its copy of the bridge is its
 * own), so the parent can read what it published.
 */
#[Group('real-db')]
class DescriptionFenceTest extends RealDatabaseTestCase
{
    use QuietNotes;
    use Forks;
    use DescribesOnTheRealQueue;

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        self::useTheDatabaseQueue($app);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->skippedClass) {
            $this->setUpDescribing();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownDescribing();
        parent::tearDown();
    }

    #[Test]
    public function a_removal_during_the_request_stores_nothing_and_nothing_is_published_after_it(): void
    {
        $this->assertReady();
        $this->requireForks();

        $owner = $this->makeRealUser();
        $s = $this->chosenOn(self::NODE_A, $owner, 'S', 'model-one', [ModelStandIn::blocked()]);
        [$id] = $this->checkedProject($owner, 'finch', "The finch tool.\n");
        $this->assertSame('queued', self::sweep());

        $dir = $this->tempDir('description-fence-remove');
        $pids = [];
        try {
            $pids['worker'] = $this->forkWorker($dir, 'worker', self::NODE_A);
            $this->waitForRequest($s, 1, $dir, 'worker');

            $remove = $this->actingAs($owner)->delete('/api/clarion-app/project-portfolio/projects/'.$id);
            $remove->assertStatus(204, (string) $remove->getContent());

            $s->release('Too late.');
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker']);
            $published = $this->portfolioPublishes($dir, 'worker');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $record = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $this->assertNotNull($record->deleted_at, 'the record stays removed');
        $this->assertNull($record->description, 'the answer is not stored');
        $this->assertNull($record->description_at);
        $this->assertNull(
            DB::table('project_portfolio_locations')->where('project_id', $id)->first(),
            'no location row comes back'
        );
        $this->assertSame([], $published, 'nothing is published after the deletion');
        $this->assertNull($this->laneRow()['attempt_id'], 'the lane is released');
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->count(), 'the request that was sent stays counted');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_move_replicated_during_the_request_discards_the_old_nodes_answer(): void
    {
        $this->assertReady();
        $this->requireForks();

        $owner = $this->makeRealUser();
        $s = $this->chosenOn(self::NODE_A, $owner, 'S', 'model-one', [ModelStandIn::blocked()]);
        [$id] = $this->checkedProject($owner, 'finch', "The finch tool.\n");
        $this->assertSame('queued', self::sweep());

        $dirB = $this->describeFixtures->plainDir('finch-on-b');
        $dir = $this->tempDir('description-fence-move');
        $pids = [];
        try {
            $pids['worker'] = $this->forkWorker($dir, 'worker', self::NODE_A);
            $this->waitForRequest($s, 1, $dir, 'worker');

            // The move made on B reaches A: the record now names B with a higher claim.
            $epoch = (int) DB::table('project_portfolio_projects')->where('id', $id)->value('holder_epoch');
            $this->applyPayload([
                'id'           => $id,
                'node_id'      => self::NODE_B,
                'location_key' => LocationKey::for(self::NODE_B, $dirB),
                'holder_epoch' => $epoch + 1000,
            ]);

            $s->release('Written on the old node.');
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker']);
            $published = $this->portfolioPublishes($dir, 'worker');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $record = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $this->assertSame(self::NODE_B, $record->node_id, 'the record keeps the new holder');
        $this->assertNull($record->description, 'the old node\'s answer is discarded');
        $this->assertNull($record->description_at);
        $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
        $this->assertNotNull($row, 'the old row is left for the old node\'s sweep');
        $this->assertNull($row->describe_attempt_id, 'the attempt is released');
        $this->assertSame([], $published, 'nothing is published');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function two_nodes_asking_at_once_store_one_new_description_a_day(): void
    {
        $this->assertReady();
        $this->requireForks();

        $owner = $this->makeRealUser();
        $t0 = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($t0);
        $sa = $this->chosenOn(self::NODE_A, $owner, 'SA', 'model-one', [ModelStandIn::ok('First description.'), ModelStandIn::blocked()]);
        $sb = $this->chosenOn(self::NODE_B, $owner, 'SB', 'model-b', [ModelStandIn::blocked()]);

        // Described on A at t0.
        [$id, $dirA] = $this->checkedProject($owner, 'finch', "The finch tool.\n");
        $this->assertSame('queued', self::sweep());
        $this->workEachNodesJobs(); // the description, then the run's next link, which ends it
        $this->assertSame('First description.', DB::table('project_portfolio_projects')->where('id', $id)->value('description'), 'premise: described on A');
        $claimA = (int) DB::table('project_portfolio_projects')->where('id', $id)->value('holder_epoch');

        // A day later it is moved to B, whose copy has another README.
        Carbon::setTestNow($t0->copy()->addHours(25));
        $dirB = $this->describeFixtures->plainDir('finch-on-b');
        file_put_contents($dirB.'/README.md', "The finch tool, as it lives on B.\n");
        $this->asNode(self::NODE_B);
        $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $dirB])->assertStatus(202);
        $this->workTheQueueOnce();
        $this->asNode(self::NODE_A);

        // A's older claim arrives late: the record names A again. A holds it
        // by the record; B by its stronger claim, not yet reasserted.
        $this->applyPayload([
            'id'           => $id,
            'node_id'      => self::NODE_A,
            'location_key' => LocationKey::for(self::NODE_A, (string) DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->value('path')),
            'holder_epoch' => $claimA,
        ]);

        // A's README changes too, and A's scan sees it.
        file_put_contents($dirA.'/README.md', "The finch tool, rewritten on A.\n");
        Carbon::setTestNow($t0->copy()->addHours(25)->addMinutes(16));
        Artisan::call('project-portfolio:scan');
        $this->settleNoteStartingPoints();
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $row = DB::table('project_portfolio_locations')->where('node_id', $node)->where('project_id', $id)->first();
            $this->assertNotNull($row, "premise: {$node} has a row");
            $this->assertNotSame(
                DB::table('project_portfolio_projects')->where('id', $id)->value('description_fingerprint'),
                $row->material_fingerprint,
                "premise: {$node} sees material other than the description's"
            );
        }

        $dir = $this->tempDir('description-fence-two-nodes');
        $pids = [];
        $holding = false;
        try {
            // Each node's job is queued only once the other node's worker is
            // in its request, so each worker takes its own node's job.
            $this->assertSame('queued', self::sweep(), 'A starts a run');
            $this->assertSame(1, DB::table('jobs')->count(), 'premise: only A\'s job is queued');
            $pids['worker-a'] = $this->forkWorker($dir, 'worker-a', self::NODE_A);
            $this->waitForRequest($sa, 2, $dir, 'worker-a');

            $this->asNode(self::NODE_B);
            $this->assertSame('queued', self::sweep(), 'B starts a run of its own');
            $this->assertSame(1, DB::table('jobs')->where('reserved_at', null)->count(), 'premise: only B\'s job is waiting');
            $this->asNode(self::NODE_A);
            $pids['worker-b'] = $this->forkWorker($dir, 'worker-b', self::NODE_B);
            $this->waitForRequest($sb, 1, $dir, 'worker-b');

            // Both requests are out at once. The parent holds the project
            // row while both answers are let go, so both writers reach it
            // before either has written, then lets it go.
            DB::beginTransaction();
            $holding = true;
            DB::table('project_portfolio_projects')->where('id', $id)->lockForUpdate()->first();
            $sa->release('Written on A.');
            $sb->release('Written on B.');
            $this->waitForProjectRowWaiters(2);
            DB::commit();
            $holding = false;
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker-a', 'worker-b']);
            $published = array_merge($this->portfolioPublishes($dir, 'worker-a'), $this->portfolioPublishes($dir, 'worker-b'));
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $record = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $this->assertContains($record->description, ['Written on A.', 'Written on B.'], 'one of the answers is stored');
        $described = array_values(array_filter(
            $published,
            static fn (array $item): bool => ($item['tableData']['id'] ?? null) === $id && ($item['tableData']['description'] ?? null) !== null
        ));
        $this->assertCount(1, $described, 'exactly one new description is published');
        $this->assertSame($record->description, $described[0]['tableData']['description'], 'the published description is the stored one');
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $row = DB::table('project_portfolio_locations')->where('node_id', $node)->where('project_id', $id)->first();
            $this->assertNull($row->describe_attempt_id, "{$node}'s attempt is released");
            $this->assertNull($row->describe_reason, "{$node}: the other answer is set aside quietly, not recorded as a failure");
            $this->assertNull($row->describe_failed_at);
        }

        // Each run's next link finds nothing; neither node describes it again within the day.
        $this->workEachNodesJobs();
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $this->asNode($node);
            $this->assertSame('nothing', self::sweep(), "{$node} has nothing to describe within the day");
        }
        $this->asNode(self::NODE_A);
        $this->assertCount(2, $sa->requests());
        $this->assertCount(1, $sb->requests());
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    private function requireForks(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }
    }

    private function asNode(string $nodeId): void
    {
        $this->app['config']->set('clarion.node_id', $nodeId);
    }

    /**
     * A started stand-in (one request at a time), registered as $name with
     * $model, given $answers, and saved over HTTP as $nodeId's analysis
     * model.
     */
    private function chosenOn(string $nodeId, User $as, string $name, string $model, array $answers): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->describeStandIns[] = $standIn;
        $server = $standIn->register($name, [$model]);
        $standIn->script(...$answers);

        $this->asNode($nodeId);
        $this->actingAs($as)->putJson('/api/clarion-app/project-portfolio/settings/analysis-model', [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ])->assertStatus(200);
        $this->asNode(self::NODE_A);

        return $standIn;
    }

    /**
     * A plain project with a README and a manifest, added over HTTP on node
     * A and checked through the queue. Returns [id, directory].
     *
     * @return array{0: string, 1: string}
     */
    private function checkedProject(User $owner, string $name, string $readme): array
    {
        $dir = $this->describeFixtures->plainDir($name);
        file_put_contents($dir.'/README.md', $readme);
        file_put_contents($dir.'/composer.json', '{"name":"acme/finch"}');

        $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $this->workTheQueueOnce();
        $id = (string) $response->json('id');
        $this->assertNotNull(
            DB::table('project_portfolio_locations')->where('project_id', $id)->value('material_fingerprint'),
            'premise: the check found material'
        );

        return [$id, $dir];
    }

    /**
     * Fork a worker for $nodeId that publishes to "{$dir}/{$role}.publishes"
     * and runs one `queue:work --once`.
     */
    private function forkWorker(string $dir, string $role, string $nodeId): int
    {
        return $this->forkChild($dir, $role, function () use ($dir, $role, $nodeId): bool {
            $this->app['config']->set('clarion.node_id', $nodeId);
            $log = "{$dir}/{$role}.publishes";
            $this->app->singleton('multichain', static fn () => new class($log) extends RecordingMultiChain {
                public function __construct(private string $log)
                {
                }

                public function publish($stream, $key, $value)
                {
                    $json = @hex2bin((string) $value);
                    file_put_contents($this->log, json_encode([
                        'stream' => (string) $stream,
                        'entry'  => $json === false ? null : json_decode($json, true),
                    ])."\n", FILE_APPEND | LOCK_EX);

                    return 'child-txid';
                }
            });
            \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
            $this->app['config']->set('eloquent-multichain-bridge.disabled', false);

            self::workOnce();

            return true;
        });
    }

    /** @return list<array> the items a worker published to this package's streams */
    private function portfolioPublishes(string $dir, string $role): array
    {
        $items = [];
        foreach (self::readLines("{$dir}/{$role}.publishes") as $line) {
            $row = json_decode($line, true);
            if (str_starts_with((string) ($row['stream'] ?? ''), 'project_portfolio')) {
                $items[] = $row['entry'] ?? [];
            }
        }

        return $items;
    }

    /** Wait (bounded) until $standIn has received $count requests; on time-out, say what the worker and the lanes show. */
    private function waitForRequest(ModelStandIn $standIn, int $count, string $dir, string $role): void
    {
        $deadline = microtime(true) + 30;
        while (count($standIn->requests()) < $count) {
            if (microtime(true) > $deadline) {
                $this->fail("the request did not reach the stand-in; {$role}: ".json_encode($this->childResult($dir, $role))
                    .'; lanes: '.json_encode(DB::table('project_portfolio_describe_lanes')->get())
                    .'; jobs: '.DB::table('jobs')->count());
            }
            usleep(50_000);
        }
    }

    /** Wait (bounded) until $count other sessions wait for the project row in a locking statement. */
    private function waitForProjectRowWaiters(int $count): void
    {
        $deadline = microtime(true) + 20;
        while (true) {
            // A statement on the project row that takes a lock (a locking
            // read or an update) and is still running is waiting for the
            // parent's lock.
            $waiting = (int) DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND INFO LIKE ? AND (INFO LIKE '%for update%' OR INFO LIKE 'update %')",
                ['%`project_portfolio_projects`%']
            )->waiting;
            if ($waiting >= $count) {
                return;
            }
            if (microtime(true) > $deadline) {
                $this->fail('timed out waiting until both writers wait for the project row; sessions: '
                    .json_encode(DB::select('SELECT ID, COMMAND, STATE, INFO FROM information_schema.PROCESSLIST')));
            }
            usleep(20_000);
        }
    }

    /** Work the queue in this process, each job as the node it was queued for. */
    private function workEachNodesJobs(): void
    {
        for ($i = 0; $i < 10 && DB::table('jobs')->count() > 0; $i++) {
            $payload = (string) DB::table('jobs')->orderBy('id')->value('payload');
            $this->asNode(str_contains($payload, self::NODE_B) ? self::NODE_B : self::NODE_A);
            $this->workTheQueueOnce();
        }
        $this->asNode(self::NODE_A);
        $this->assertSame(0, DB::table('jobs')->count(), 'the queue is worked');
    }

    /** Apply one project item through the real datastream:new-block. */
    private function applyPayload(array $tableData): void
    {
        $item = json_encode(['tableName' => 'project_portfolio_projects', 'tableData' => $tableData]);
        $block = ['vout' => [['items' => [['data' => bin2hex((string) $item)]]]]];
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]), 'the item applied');
    }
}
