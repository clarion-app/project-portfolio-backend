<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * Q-R6 (US8): a check finishing on the old node after the move writes
 * nothing. A forked `CheckProjectJob` whose git wrapper script blocks on a
 * FIFO; the parent applies the move's payload through `datastream:new-block`
 * (the record now names the new holder), then releases the FIFO. The writer
 * (which locks the location row, then the project row, on the real engine)
 * takes the verdict and finds `Superseded`, so it discards: the record
 * keeps the new holder and facts, the old location row is untouched by the
 * writer, nothing is published. SQLite ignores the row lock, so this is a
 * real-engine test.
 */
#[Group('real-db')]
class MoveDuringCheckTest extends RealDatabaseTestCase
{
    use Forks;

    /** The queue table the add's check job is queued to, truncated before each test. */
    protected array $seedTables = ['jobs'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 90,
            'after_commit' => false,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->skippedClass) {
            $this->ensureJobsTable();
        }
    }

    #[Test]
    public function a_check_finishing_on_the_old_node_after_the_move_writes_nothing(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = $this->makeRealUser();
        $fixtures = new ProjectFixtures();
        $dirA = $fixtures->gitRepo('repo');
        $dirB = $fixtures->plainDir('code-b');
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());
        $this->app['config']->set('project-portfolio.git_binary', $fixtures->bin('git-fifo'));

        // Add the project (queues the check job).
        $add = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dirA]);
        $add->assertStatus(201, $add->getContent());
        $id = (string) $add->json('id');

        $workDir = $this->tempDir('move-during-check');
        // The git-fifo blocks on a FIFO named by the check's working directory.
        $fifo = '/tmp/pp-git-fifo-'.substr(hash('sha256', $dirA), 0, 20).'.fifo';

        $pids = [];
        try {
            $pids['checker'] = $this->forkChild($workDir, 'checker', function () use ($workDir) {
                // Publishes from this process go to a file (the in-memory
                // recording bridge is a copy; the file is the shared channel).
                $this->app->singleton('multichain', function () use ($workDir) {
                    return new class($workDir) {
                        public function __construct(private string $dir) {}
                        public function publish($stream, $key, $value)
                        {
                            file_put_contents("{$this->dir}/checker-publishes.log", (string) $stream."\n", FILE_APPEND | LOCK_EX);

                            return 'child-txid';
                        }
                        public function __call($method, $arguments) { return null; }
                    };
                });
                \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
                config(['eloquent-multichain-bridge.disabled' => false]);

                // Run the queued check job: it claims the location, then runs
                // the check, whose git blocks on the FIFO.
                $this->workQueueOnce();

                return true;
            });

            // Wait until the child has claimed the location (it is in the
            // check, about to block on git), then let it block.
            $this->waitForClaim($id, $workDir);
            usleep(300_000); // the child is now blocked on the FIFO

            // The parent applies the move's payload through
            // datastream:new-block: the record now names B (the new holder,
            // a higher epoch).
            $epoch = (int) DB::table('project_portfolio_projects')->where('id', $id)->value('holder_epoch');
            $this->applyMovePayload($id, self::NODE_B, $dirB, $epoch + 1000);

            // Release the FIFO: the check completes, the writer tries to
            // write, and the fence finds Superseded.
            $this->releaseFifo($fifo);
            $this->waitForChildren($pids);
        } finally {
            $this->releaseFifo($fifo);
            $this->waitForChildren($pids);
            $this->removeDir($workDir);
            @unlink($fifo);
            @unlink($fifo.'.released');
            $fixtures->cleanup();
        }

        $record = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $this->assertSame(self::NODE_B, $record->node_id, 'the record keeps the new holder (B)');

        $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
        $this->assertNotNull($row, 'the old location row still exists (the writer did not delete it)');
        $this->assertNull($row->last_checked_at, 'the old location row is untouched by the writer (the check was discarded)');

        $publishes = $this->readLines($workDir.'/checker-publishes.log');
        $this->assertSame([], $publishes, 'nothing is published (the writer discarded the superseded result)');
    }

    // ------------------------------------------------------------------

    /** Wait until the child has claimed the location (claim_token is set). */
    private function waitForClaim(string $id, string $workDir): void
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $token = DB::table('project_portfolio_locations')
                ->where('node_id', self::NODE_A)
                ->where('project_id', $id)
                ->value('claim_token');
            if ($token !== null) {
                return;
            }
            usleep(5_000);
        }
        $this->fail('the child did not claim the location in time; child result: '.json_encode($this->childResult($workDir, 'checker')));
    }

    /**
     * Release the blocked git: write a byte to the FIFO. The write is bounded
     * (a FIFO open for writing blocks until a reader opens it), so a release
     * with no blocked git never hangs the test. Idempotent once released.
     */
    private function releaseFifo(string $fifo): void
    {
        if (file_exists($fifo.'.released') || ! file_exists($fifo)) {
            return;
        }
        @shell_exec('timeout 5 sh -c '.escapeshellarg('printf x > '.escapeshellarg($fifo)).' 2>/dev/null');
    }

    /** Apply the move's payload through the real datastream:new-block (the record now names $nodeId). */
    private function applyMovePayload(string $id, string $nodeId, string $dir, int $epoch): void
    {
        $item = json_encode(['tableName' => 'project_portfolio_projects', 'tableData' => [
            'id'           => $id,
            'node_id'      => $nodeId,
            'location_key' => LocationKey::for($nodeId, $dir),
            'holder_epoch' => $epoch,
        ]]);
        $block = ['vout' => [['items' => [['data' => bin2hex($item)]]]]];
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $exit = Artisan::call('datastream:new-block', ['data' => json_encode($block)]);
        $this->assertSame(0, $exit, 'the move\'s payload applied');
    }

    /** One real queue worker takes one job off the database queue. */
    private function workQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => 'default',
        ]);
    }

    private function ensureJobsTable(): void
    {
        if (DB::getSchemaBuilder()->hasTable('jobs')) {
            return;
        }

        DB::statement('CREATE TABLE jobs (
            id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            queue varchar(255) NOT NULL,
            payload longtext NOT NULL,
            attempts tinyint unsigned NOT NULL,
            reserved_at int unsigned NULL,
            available_at int unsigned NOT NULL,
            created_at int unsigned NOT NULL
        )');
    }

    private function makeRealUser(): User
    {
        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Move During Check User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }
}
