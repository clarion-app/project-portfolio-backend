<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * The move chooses its lock order from whether this node has its own
 * location row for the project, read just before its transaction opens.
 * Here that row appears in between: another move of the same project to
 * this node (played by the parent, which holds the record and has
 * inserted this node's row without committing) is in progress when the
 * move reads, so the move sees no row and locks the record first; a
 * removal of the project on this node waits for the new row. When the
 * parent commits, the removal holds the row and wants the record, and the
 * move holds the record and wants the row: MariaDB picks a victim.
 *
 * The move must never answer 500 for this: it retries with a fresh read
 * (the row now exists, so it waits for the removal and then finds the
 * project gone: 404). The removal goes through. Nothing is left on this
 * node for the removed project.
 */
#[Group('real-db')]
class MoveLockWindowTest extends RealDatabaseTestCase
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

    protected function tearDown(): void
    {
        $this->app['config']->set('clarion.node_id', self::NODE_A);
        parent::tearDown();
    }

    #[Test]
    public function a_row_that_appears_between_the_moves_check_and_its_transaction_never_makes_the_move_fail_with_a_500(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = $this->makeRealUser();
        $fixtures = new ProjectFixtures();
        $dirOnB = $fixtures->plainDir('kestrel-on-b');
        $dirOther = $fixtures->plainDir('kestrel-other-move');
        $dirMove = $fixtures->plainDir('kestrel-move');
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());

        // Held by node B; node A has no row of its own.
        $this->app['config']->set('clarion.node_id', self::NODE_B);
        $add = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dirOnB]);
        $add->assertStatus(201, (string) $add->getContent());
        $id = (string) $add->json('id');
        $this->app['config']->set('clarion.node_id', self::NODE_A);
        $this->assertNull(
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first(),
            'premise: node A has no row for the project'
        );

        $workDir = $this->tempDir('move-lock-window');
        $pids = [];
        $holding = false;
        try {
            // The other move, in progress: the record locked and taken by
            // node A, node A's new row inserted, nothing committed.
            DB::beginTransaction();
            $holding = true;
            $record = DB::table('project_portfolio_projects')->where('id', $id)->lockForUpdate()->first();
            $this->assertNotNull($record, 'premise: the project exists');
            $rowOnB = (array) DB::table('project_portfolio_locations')->where('node_id', self::NODE_B)->where('project_id', $id)->first();
            $this->assertNotSame([], $rowOnB, 'premise: node B holds a row');
            $epoch = (int) $record->holder_epoch + 1;
            DB::table('project_portfolio_projects')->where('id', $id)->update([
                'node_id'      => self::NODE_A,
                'location_key' => LocationKey::for(self::NODE_A, $dirOther),
                'holder_epoch' => $epoch,
            ]);
            DB::table('project_portfolio_locations')->insert(array_merge($rowOnB, [
                'node_id'      => self::NODE_A,
                'path'         => $dirOther,
                'path_hash'    => hash('sha256', $dirOther),
                'holder_epoch' => $epoch,
                'claim_token'  => null,
            ]));

            $pids['mover'] = $this->forkChild($workDir, 'mover', function () use ($workDir, $user, $id, $dirMove): array {
                self::captureLog("{$workDir}/mover.log");
                $response = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $dirMove]);

                return ['status' => $response->status(), 'reason' => $response->json('reason')];
            });
            $this->waitForWaiters('project_portfolio_projects', 1);

            $pids['remover'] = $this->forkChild($workDir, 'remover', function () use ($workDir, $user, $id): array {
                self::captureLog("{$workDir}/remover.log");
                $response = $this->actingAs($user)->delete('/api/clarion-app/project-portfolio/projects/'.$id);

                return ['status' => $response->status()];
            });
            $this->waitForWaiters('project_portfolio_locations', 1);

            DB::commit();
            $holding = false;
            $this->waitForChildren($pids);
            $mover = $this->childResult($workDir, 'mover');
            $remover = $this->childResult($workDir, 'remover');
            $moverLog = implode("\n", self::readLines("{$workDir}/mover.log"));
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($workDir);
            $fixtures->cleanup();
        }

        $this->assertIsArray($mover, 'the move finished and reported');
        $this->assertTrue($mover['ok'], 'mover: '.($mover['error'] ?? ''));
        $this->assertIsArray($remover, 'the removal finished and reported');
        $this->assertTrue($remover['ok'], 'remover: '.($remover['error'] ?? ''));

        $this->assertNotSame(500, $mover['value']['status'], 'the move never fails with a 500; it logged: '.$moverLog);
        $this->assertSame('', $moverLog, 'the move logged nothing');
        $this->assertSame(204, $remover['value']['status'], 'the removal goes through');
        $this->assertSame(404, $mover['value']['status'], 'the move then finds the project removed');

        $this->assertNotNull(DB::table('project_portfolio_projects')->where('id', $id)->value('deleted_at'), 'the project is removed');
        $this->assertSame(0, DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->count(), 'nothing is left on node A');
        $this->assertSame(0, DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('path', $dirMove)->count(), 'the move added no row');
    }

    /**
     * Wait (bounded) until $count other sessions wait in a locking read
     * of $table.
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

    /** In a child: append every warning or worse it logs, with its context, to $path. */
    private static function captureLog(string $path): void
    {
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use ($path): void {
            if (in_array($event->level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                self::logLine($path, $event->level.' '.$event->message.' '.json_encode($event->context));
            }
        });
    }

    private function makeRealUser(): User
    {
        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Move User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }
}
