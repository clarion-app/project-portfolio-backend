<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\PortfolioOperations;
use Tests\Support\ProjectFixtures;

/**
 * A project removed while its move waits for the project's lock answers
 * the move with the same fixed not-found sentence as any other project
 * that is not in the portfolio, with `app.debug` on.
 *
 * The parent plays the removal: it locks the project's record (and no
 * location row, so the move's location-then-record lock order cannot
 * deadlock against it). The move, in a child, passes the controller's own
 * lookup (a plain read) and then waits in its locked lookup of the
 * record. Only once the parent sees that wait does it mark the project
 * removed and commit; the move's locked lookup then finds nothing.
 */
#[Group('real-db')]
class MoveNotFoundRaceTest extends RealDatabaseTestCase
{
    use Forks;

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

        if (!$this->skippedClass && !DB::getSchemaBuilder()->hasTable('jobs')) {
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

    #[Test]
    public function a_project_removed_while_its_move_waits_for_the_lock_answers_the_fixed_not_found_sentence(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = $this->makeRealUser();
        $fixtures = new ProjectFixtures();
        $dir = $fixtures->plainDir('osprey');
        $target = $fixtures->plainDir('osprey-moved');
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());

        $add = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $add->assertStatus(201, (string) $add->getContent());
        $id = (string) $add->json('id');
        $locationsBefore = $this->locations();
        $this->assertCount(1, $locationsBefore, 'premise: this node holds the project at one location');
        $jobsBefore = DB::table('jobs')->count();
        $this->assertSame(1, $jobsBefore, 'premise: the add queued its check');

        $debugBefore = (bool) $this->app['config']->get('app.debug');
        $workDir = $this->tempDir('move-not-found-race');
        $pids = [];
        $holding = false;
        try {
            $this->app['config']->set('app.debug', true);

            // The removal, in progress: the record locked, nothing else.
            DB::beginTransaction();
            $holding = true;
            $this->assertNotNull(
                DB::table('project_portfolio_projects')->where('id', $id)->lockForUpdate()->first(),
                'premise: the project exists'
            );

            $pids['mover'] = $this->forkChild($workDir, 'mover', function () use ($user, $id, $target): array {
                $response = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $target]);

                return ['status' => $response->status(), 'body' => (string) $response->getContent()];
            });
            $this->waitForWaiters('project_portfolio_projects', 1);

            DB::table('project_portfolio_projects')->where('id', $id)->update(['deleted_at' => now()]);
            DB::commit();
            $holding = false;

            $this->waitForChildren($pids);
            $mover = $this->childResult($workDir, 'mover');
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($workDir);
            $this->app['config']->set('app.debug', $debugBefore);
            $fixtures->cleanup();
        }

        $this->assertIsArray($mover, 'the move finished and reported');
        $this->assertTrue($mover['ok'], 'mover: '.($mover['error'] ?? ''));
        $body = $mover['value']['body'];
        $this->assertSame(404, $mover['value']['status'], 'the move finds the project removed: '.$body);
        $this->assertSame(PortfolioOperations::NOT_FOUND, json_decode($body, true), 'the fixed not-found body: '.$body);
        foreach (['"exception"', '"file"', '"line"', '"trace"', 'ClarionApp', 'Illuminate', 'Laravel', 'Symfony', $id, $dir, $target] as $leak) {
            $this->assertStringNotContainsString($leak, $body, 'the body carries no internal detail');
        }

        $this->assertNotNull(DB::table('project_portfolio_projects')->where('id', $id)->value('deleted_at'), 'the project stays removed');
        $this->assertSame($locationsBefore, $this->locations(), 'no location row changed');
        $this->assertSame($jobsBefore, DB::table('jobs')->count(), 'the move queued no check');
    }

    /** @return list<array<string, mixed>> every location row, in a fixed order */
    private function locations(): array
    {
        return DB::table('project_portfolio_locations')->orderBy('node_id')->orderBy('project_id')->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    /**
     * Wait (bounded) until $count other sessions wait in a locking read
     * of $table; fail, never skip, when they do not.
     */
    private function waitForWaiters(string $table, int $count): void
    {
        $deadline = microtime(true) + 20;
        while (true) {
            $waiting = (int) DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND INFO LIKE ? AND INFO LIKE '%for update%'",
                ['%`'.$table.'`%']
            )->waiting;
            if ($waiting >= $count) {
                return;
            }
            if (microtime(true) > $deadline) {
                $this->fail("timed out waiting until {$count} sessions wait for a row of {$table}; sessions: "
                    .json_encode(DB::select('SELECT ID, COMMAND, STATE, INFO FROM information_schema.PROCESSLIST')));
            }
            usleep(20_000);
        }
    }

    private function makeRealUser(): User
    {
        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Move Race User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }
}
