<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * Q-R3: two forked processes run `project-portfolio:scan` against the same
 * MariaDB with several due projects. The claim (compare-and-set, a row
 * lock on the real engine) ensures each project is checked once: the git
 * wrapper's log shows one status call per project. SQLite ignores the row
 * lock, so this is a real-engine test.
 */
#[Group('real-db')]
class ScanClaimConcurrencyTest extends RealDatabaseTestCase
{
    use Forks;

    /** The queue table the add's check job is queued to (never run here). */
    protected array $seedTables = ['jobs'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // A real database queue on the provisioned connection, so the add's
        // check job is queued (and never run) and only the sweep can check.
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
    public function two_concurrent_sweeps_check_each_due_project_once(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $fixtures = new ProjectFixtures();
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());
        $this->app['config']->set('project-portfolio.git_binary', $fixtures->bin('git-logging'));

        // Several due projects.
        $ids = [];
        $logPaths = [];
        for ($i = 0; $i < 4; $i++) {
            $dir = $fixtures->gitRepo('repo-'.$i);
            $response = $this->actingAs($this->makeRealUser())
                ->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
            $response->assertStatus(201, $response->getContent());
            $ids[] = $response->json('id');
            $logPaths[] = self::logPathFor($dir);
        }
        $this->makeDue($ids);

        $workDir = $this->tempDir('scan-claim');
        $pids = [];
        try {
            foreach (['first', 'second'] as $role) {
                $pids[$role] = $this->forkChild($workDir, $role, function () use ($workDir, $role) {
                    self::awaitGo($workDir, $role);
                    Artisan::call('project-portfolio:scan');

                    return true;
                });
            }
            $this->releaseWhenReady($workDir, ['first', 'second']);
            $this->waitForChildren($pids);
        } finally {
            $this->removeDir($workDir);
            $fixtures->cleanup();
        }

        // Each project is checked once (one status call per project). The
        // wrapper logs are removed whether or not the assertions pass.
        try {
            foreach ($logPaths as $log) {
                $content = is_file($log) ? (string) file_get_contents($log) : '';
                $this->assertSame(
                    1,
                    substr_count($content, 'status --porcelain'),
                    'each project is checked once (the claim is a row lock on the real engine)'
                );
            }
        } finally {
            foreach ($logPaths as $log) {
                @unlink($log);
            }
        }
    }

    // ------------------------------------------------------------------

    /** Make the given locations (on node A) due (next_check_at in the past, claim free). */
    private function makeDue(array $ids): void
    {
        foreach ($ids as $id) {
            DB::table('project_portfolio_locations')
                ->where('node_id', self::NODE_A)
                ->where('project_id', $id)
                ->update([
                    'next_check_at' => date('Y-m-d H:i:s', time() - 60),
                    'claim_token'   => null,
                    'claimed_until' => null,
                ]);
        }
    }

    /** The wrapper log for a call whose cwd is $cwd (the fallback derives it from $PWD). */
    private static function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    private function makeRealUser(): \ClarionApp\Backend\Models\User
    {
        $user = new \ClarionApp\Backend\Models\User();
        $user->id = (string) \Illuminate\Support\Str::uuid();
        $user->name = 'Scan User';
        $user->email = \Illuminate\Support\Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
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
