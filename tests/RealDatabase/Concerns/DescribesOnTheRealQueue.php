<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;

/**
 * Description work on MariaDB the way a node runs it: projects added over
 * HTTP and checked through the database queue, the setting saved over
 * HTTP, the describe sweep through Artisan, and the description jobs
 * worked by forked `queue:work --once` workers on their own connections,
 * against a real stand-in model server.
 *
 * For a RealDatabaseTestCase that also uses Forks. The class calls
 * useTheDatabaseQueue() from getEnvironmentSetUp(), setUpDescribing() from
 * setUp() and tearDownDescribing() from tearDown(), and lists
 * DESCRIBE_SEED_TABLES in its $seedTables.
 */
trait DescribesOnTheRealQueue
{
    /** The tables these tests create on the throwaway database, truncated before each test. */
    protected const DESCRIBE_SEED_TABLES = ['jobs', 'failed_jobs', 'users'];

    private ?ProjectFixtures $describeFixtures = null;

    /** @var list<ModelStandIn> */
    private array $describeStandIns = [];

    /** @var array<string, string> README marker => project id */
    private array $describeMarkers = [];

    /** A real database queue on the provisioned connection, failures recorded in failed_jobs. */
    protected static function useTheDatabaseQueue($app, int $retryAfter = 90): void
    {
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => $retryAfter,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.failed', [
            'driver'   => 'database-uuids',
            'database' => null,
            'table'    => 'failed_jobs',
        ]);
    }

    protected function setUpDescribing(): void
    {
        $this->ensureDescribeTables();
        $this->describeFixtures = new ProjectFixtures();
        $this->app['config']->set('project-portfolio.allowed_roots', $this->describeFixtures->root());
    }

    protected function tearDownDescribing(): void
    {
        foreach ($this->describeStandIns as $standIn) {
            $standIn->stop();
        }
        $this->describeStandIns = [];
        $this->describeFixtures?->cleanup();
        $this->describeFixtures = null;
    }

    /**
     * $count plain projects owned by $owner, each with a README carrying a
     * unique marker, added over HTTP and checked through the queue.
     *
     * @return list<string> their ids, in the order added
     */
    protected function checkedProjects(int $count, User $owner): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $dir = $this->describeFixtures->plainDir('describe-'.Str::lower(Str::random(10)));
            $marker = 'Marker '.Str::random(12).'.';
            file_put_contents($dir.'/README.md', $marker."\n");

            $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
            $response->assertStatus(201, (string) $response->getContent());
            $this->workTheQueueOnce();

            $id = (string) $response->json('id');
            $this->assertNotNull(
                DB::table('project_portfolio_locations')->where('project_id', $id)->value('material_fingerprint'),
                'premise: the check found material'
            );
            $this->describeMarkers[$marker] = $id;
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * A started stand-in answering several requests at once (so overlapping
     * requests would show in its log), registered with one model that is
     * saved as this node's analysis model over HTTP.
     */
    protected function chosenStandIn(User $as, array $answer): ModelStandIn
    {
        $standIn = ModelStandIn::start(4);
        $this->describeStandIns[] = $standIn;
        $server = $standIn->register('S', ['model-one']);
        $standIn->answer($answer);

        $this->actingAs($as)->putJson('/api/clarion-app/project-portfolio/settings/analysis-model', [
            'server_id' => (string) $server->id,
            'model'     => 'model-one',
        ])->assertStatus(200);

        return $standIn;
    }

    /** One describe sweep; returns the outcome it prints. */
    protected static function sweep(): string
    {
        Artisan::call('project-portfolio:describe');

        return trim(Artisan::output());
    }

    /** One `queue:work --once` in this process, with fresh scoped instances. */
    protected function workTheQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');
        self::workOnce();
    }

    private static function workOnce(): void
    {
        app()->forgetScopedInstances();
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => 'default',
        ]);
    }

    /**
     * Fork $count workers. Each waits for the go, then runs
     * `queue:work --once` again and again until "{$dir}/stop" exists,
     * logging every job it starts (id, attempts) to "{$dir}/processing".
     *
     * @return array<string, int> role => pid
     */
    protected function forkWorkers(string $dir, int $count): array
    {
        $pids = [];
        for ($i = 1; $i <= $count; $i++) {
            $role = 'worker-'.$i;
            $pids[$role] = $this->forkChild($dir, $role, static function () use ($dir, $role): int {
                Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($dir, $role): void {
                    self::logLine("{$dir}/processing", json_encode([
                        'worker'   => $role,
                        'job'      => (string) $event->job->getJobId(),
                        'attempts' => $event->job->attempts(),
                    ]));
                });
                self::awaitGo($dir, $role);

                $rounds = 0;
                $deadline = microtime(true) + 80;
                while (!is_file("{$dir}/stop") && microtime(true) < $deadline) {
                    self::workOnce();
                    $rounds++;
                    usleep(20_000);
                }

                return $rounds;
            });
        }

        return $pids;
    }

    /** @return list<array{worker: string, job: string, attempts: int}> every job start the workers logged */
    protected static function jobStarts(string $dir): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true), self::readLines("{$dir}/processing"));
    }

    /** Wait (bounded) until $condition holds; fails when it never does. */
    protected function waitUntil(callable $condition, float $seconds, string $what): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $this->fail("timed out waiting until {$what}");
            }
            usleep(50_000);
        }
    }

    /** @return array<string, mixed> this node's lane row (fails when absent) */
    protected function laneRow(): array
    {
        $lane = DB::table('project_portfolio_describe_lanes')->where('node_id', self::NODE_A)->first();
        $this->assertNotNull($lane, 'a run lane exists');

        return (array) $lane;
    }

    /** Every child finished its work without an error. */
    protected function assertChildrenOk(string $dir, array $roles): void
    {
        foreach ($roles as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertNotNull($result, "{$role} finished");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
        }
    }

    /** No two requests the stand-in received were in progress at the same time. */
    protected function assertNoOverlap(ModelStandIn $standIn): void
    {
        $requests = $standIn->requests();
        usort($requests, static fn (array $a, array $b): int => $a['started_at'] <=> $b['started_at']);
        for ($i = 1, $n = count($requests); $i < $n; $i++) {
            $this->assertNotNull($requests[$i - 1]['ended_at'], 'every request was answered');
            $this->assertGreaterThanOrEqual(
                $requests[$i - 1]['ended_at'],
                $requests[$i]['started_at'],
                'no request starts before the previous one has ended (one at a time on the node)'
            );
        }
    }

    /** @return list<string> the project each request was for, in the order received */
    protected function requestedProjects(ModelStandIn $standIn): array
    {
        $requests = $standIn->requests();
        usort($requests, static fn (array $a, array $b): int => $a['started_at'] <=> $b['started_at']);

        return array_map(function (array $request): string {
            $text = implode("\n", array_map(static fn (array $m): string => (string) ($m['content'] ?? ''), $request['messages'] ?? []));
            $this->assertSame(1, preg_match('/Marker [A-Za-z0-9]+\./', $text, $m), 'each request carries one README marker');
            $this->assertArrayHasKey($m[0], $this->describeMarkers, 'the request is for a known project');

            return $this->describeMarkers[$m[0]];
        }, $requests);
    }

    protected function assertNoFailedJobs(): void
    {
        $this->assertSame(
            [],
            DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(),
            'no job failed'
        );
    }

    protected function makeRealUser(): User
    {
        $id = (string) Str::uuid();

        return User::forceCreate([
            'id'       => $id,
            'name'     => 'Describe User',
            'email'    => 'describe-'.$id.'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }

    /** The queue, failed-job and user tables, on the throwaway database only. */
    private function ensureDescribeTables(): void
    {
        if (!Schema::hasTable('jobs')) {
            DB::statement('CREATE TABLE jobs (
                id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                queue varchar(255) NOT NULL,
                payload longtext NOT NULL,
                attempts tinyint unsigned NOT NULL,
                reserved_at int unsigned NULL,
                available_at int unsigned NOT NULL,
                created_at int unsigned NOT NULL,
                KEY jobs_queue_index (queue)
            )');
        }
        if (!Schema::hasTable('failed_jobs')) {
            DB::statement('CREATE TABLE failed_jobs (
                id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                uuid varchar(255) NOT NULL UNIQUE,
                connection text NOT NULL,
                queue text NOT NULL,
                payload longtext NOT NULL,
                exception longtext NOT NULL,
                failed_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
            )');
        }
        if (!Schema::hasTable('users')) {
            Schema::create('users', function ($table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }
}
