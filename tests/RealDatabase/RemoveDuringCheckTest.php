<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * Q-R7: a removal during a check discards the result. A forked
 * `CheckProjectJob` whose git (`bin/git-fifo`) blocks; the parent removes
 * the project through the HTTP kernel, then releases the FIFO. The writer
 * (which locks the location row, then the project row, on the real engine)
 * finds no location and discards: no location row reappears, the record
 * stays trashed, nothing is published after the deletion. SQLite ignores
 * the row lock, so this is a real-engine test.
 */
#[Group('real-db')]
class RemoveDuringCheckTest extends RealDatabaseTestCase
{
    use Forks;

    /** The queue table the add's check job is queued to. */
    protected array $seedTables = ['jobs'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // A real database queue on the provisioned connection, so the add's
        // check job is queued and the forked worker can run it.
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
    public function a_removal_during_a_check_discards_the_result(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = $this->makeRealUser();
        $fixtures = new ProjectFixtures();
        $dir = $fixtures->gitRepo('repo');
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());
        $this->app['config']->set('project-portfolio.git_binary', $fixtures->bin('git-fifo'));

        // Add the project (queues the check job).
        $add = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $add->assertStatus(201, $add->getContent());
        $id = (string) $add->json('id');

        $workDir = $this->tempDir('remove-during-check');
        // The git-fifo blocks on a FIFO named by the check's working directory.
        $fifo = '/tmp/pp-git-fifo-'.substr(hash('sha256', $dir), 0, 20).'.fifo';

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

            // The parent removes the project through the HTTP kernel.
            $remove = $this->actingAs($user)->delete('/api/clarion-app/project-portfolio/projects/'.$id);
            $remove->assertStatus(204, $remove->getContent());

            // Release the FIFO: the child's git returns, the check completes,
            // and the writer tries to write.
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

        $this->assertNull(
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first(),
            'no location row reappears (the writer discarded the result)'
        );
        $record = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $this->assertNotNull($record, 'the record still exists');
        $this->assertNotNull($record->deleted_at, 'the record stays trashed');

        $publishes = $this->readLines($workDir.'/checker-publishes.log');
        $this->assertSame([], $publishes, 'nothing is published after the deletion');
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

    private function makeRealUser(): \ClarionApp\Backend\Models\User
    {
        $user = new \ClarionApp\Backend\Models\User();
        $user->id = (string) \Illuminate\Support\Str::uuid();
        $user->name = 'Remove User';
        $user->email = \Illuminate\Support\Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }

    /** Run one queued job on the database queue (the add's check job). */
    private function workQueueOnce(): void
    {
        \Illuminate\Support\Facades\Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) config('project-portfolio.queue', 'default'),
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
}
