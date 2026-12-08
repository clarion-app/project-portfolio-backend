<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * Q-R5 (US8): the move on strict MariaDB. `location_key` (char 36), both
 * `holder_epoch` columns (a millisecond value beyond 2^32) and the longest
 * `directory_name` written by a real move; an add and a move of the same
 * path at once (forked) → one location row, the loser `already_added`; two
 * moves of one project at once → one move, the other `already_held_here`;
 * a replicated stale item giving two live rows the same `location_key`
 * applies through `datastream:new-block` without error (the index is not
 * unique). The move tests are red until the move lands (T096); the
 * non-unique-index test guards an existing schema invariant.
 */
#[Group('real-db')]
class MoveTest extends RealDatabaseTestCase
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

    // ---- Q-R5: the longest values written by a real move ----

    #[Test]
    public function the_longest_location_key_holder_epoch_and_directory_name_are_stored_by_a_real_move(): void
    {
        $this->assertReady();
        $fixtures = new ProjectFixtures();
        try {
            // A 255-character basename (the longest directory_name); the move
            // rewrites the holder triple and the directory name.
            $dirA = $fixtures->plainDir(str_repeat('a', 255));
            $dirB = $fixtures->plainDir(str_repeat('b', 255));
            $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());
            $user = $this->makeRealUser();

            $add = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dirA]);
            $add->assertStatus(201, $add->getContent());
            $id = (string) $add->json('id');

            $move = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $dirB]);
            $move->assertStatus(202, $move->getContent()); // the move is accepted

            $record = DB::table('project_portfolio_projects')->where('id', $id)->first();
            $this->assertSame(36, strlen((string) $record->location_key), 'the location_key (char 36) is written by the move');
            $this->assertGreaterThan(4294967296, (int) $record->holder_epoch, 'the record\'s holder_epoch is a millisecond value beyond 2^32');
            $this->assertSame(255, strlen((string) $record->directory_name), 'the longest directory_name is written by the move');

            $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
            $this->assertGreaterThan(4294967296, (int) $row->holder_epoch, 'the location row\'s holder_epoch is a millisecond value beyond 2^32');
        } finally {
            $fixtures->cleanup();
        }
    }

    // ---- Q-R5: an add and a move of the same path at once ----

    #[Test]
    public function an_add_and_a_move_of_the_same_path_at_once_yield_one_location_row_and_a_refusal(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = $this->makeRealUser();
        $fixtures = new ProjectFixtures();
        $dirHeld = $fixtures->plainDir('held');
        $dirTarget = $fixtures->plainDir('target');
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());

        // A project held by A (the one that will be moved to the target).
        $addHeld = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dirHeld]);
        $addHeld->assertStatus(201, $addHeld->getContent());
        $heldId = (string) $addHeld->json('id');

        $workDir = $this->tempDir('add-vs-move');
        $addUrl = '/api/clarion-app/project-portfolio/projects';
        $moveUrl = '/api/clarion-app/project-portfolio/projects/'.$heldId.'/move';

        try {
            $pids = [];
            foreach (['adder', 'mover'] as $role) {
                $pids[$role] = $this->forkChild($workDir, $role, function () use ($user, $dirTarget, $addUrl, $moveUrl, $workDir, $role) {
                    self::awaitGo($workDir, $role);
                    $response = $role === 'adder'
                        ? $this->actingAs($user)->post($addUrl, ['path' => $dirTarget])
                        : $this->actingAs($user)->post($moveUrl, ['path' => $dirTarget]);

                    return ['status' => $response->status(), 'reason' => $response->json('reason')];
                });
            }
            $this->releaseWhenReady($workDir, ['adder', 'mover']);
            $this->waitForChildren($pids);
            $adder = $this->childResult($workDir, 'adder');
            $mover = $this->childResult($workDir, 'mover');
        } finally {
            $this->removeDir($workDir);
            $fixtures->cleanup();
        }

        $this->assertIsArray($adder, 'adder finished and reported');
        $this->assertIsArray($mover, 'mover finished and reported');
        $this->assertTrue($adder['ok'], 'adder: '.($adder['error'] ?? ''));
        $this->assertTrue($mover['ok'], 'mover: '.($mover['error'] ?? ''));

        $statuses = [(int) $adder['value']['status'], (int) $mover['value']['status']];
        sort($statuses);
        // Either may win the race: the add (201) or the move (202); the
        // other is refused.
        $this->assertContains($statuses, [[201, 422], [202, 422]], 'one write succeeds, the other is refused');
        $reasons = [$adder['value']['reason'], $mover['value']['reason']];
        $this->assertContains('already_added', $reasons, 'the loser is refused already_added');

        $this->assertSame(
            1,
            DB::table('project_portfolio_locations')->where('path_hash', hash('sha256', $dirTarget))->count(),
            'one location row for the target path'
        );
    }

    // ---- Q-R5: two moves of one project at once ----

    #[Test]
    public function two_moves_of_one_project_at_once_yield_one_move_and_a_refusal(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = $this->makeRealUser();
        $fixtures = new ProjectFixtures();
        $dirHeld = $fixtures->plainDir('held');
        $dirTarget = $fixtures->plainDir('target');
        $this->app['config']->set('project-portfolio.allowed_roots', $fixtures->root());

        $addHeld = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dirHeld]);
        $addHeld->assertStatus(201, $addHeld->getContent());
        $heldId = (string) $addHeld->json('id');

        $workDir = $this->tempDir('move-vs-move');
        $moveUrl = '/api/clarion-app/project-portfolio/projects/'.$heldId.'/move';

        try {
            $pids = [];
            foreach (['first', 'second'] as $role) {
                $pids[$role] = $this->forkChild($workDir, $role, function () use ($user, $dirTarget, $moveUrl, $workDir, $role) {
                    self::awaitGo($workDir, $role);
                    $response = $this->actingAs($user)->post($moveUrl, ['path' => $dirTarget]);

                    return ['status' => $response->status(), 'reason' => $response->json('reason')];
                });
            }
            $this->releaseWhenReady($workDir, ['first', 'second']);
            $this->waitForChildren($pids);
            $first = $this->childResult($workDir, 'first');
            $second = $this->childResult($workDir, 'second');
        } finally {
            $this->removeDir($workDir);
            $fixtures->cleanup();
        }

        $this->assertIsArray($first, 'first finished and reported');
        $this->assertIsArray($second, 'second finished and reported');
        $this->assertTrue($first['ok'], 'first: '.($first['error'] ?? ''));
        $this->assertTrue($second['ok'], 'second: '.($second['error'] ?? ''));

        $statuses = [(int) $first['value']['status'], (int) $second['value']['status']];
        sort($statuses);
        $this->assertSame([202, 409], $statuses, 'one move succeeds, the other is refused');
        $reasons = [$first['value']['reason'], $second['value']['reason']];
        $this->assertContains('already_held_here', $reasons, 'the loser is refused already_held_here');
    }

    // ---- Q-R5: the location_key index is not unique ----

    #[Test]
    public function a_replicated_stale_item_giving_two_live_rows_the_same_location_key_applies_without_error(): void
    {
        $this->assertReady();
        // Two live projects whose records carry the same location_key (a
        // stale item's key that a live row now has). The bridged
        // location_key index is not unique, so applying the item must not
        // abort the block.
        $key = str_pad('k', 36, '0');
        $idA = (string) Str::uuid();
        $idB = (string) Str::uuid();
        $now = \Carbon\Carbon::now('UTC')->toDateTimeString();
        foreach ([[$idA, self::NODE_A, 1000, 'a'], [$idB, self::NODE_B, 2000, 'b']] as [$id, $node, $epoch, $name]) {
            DB::table('project_portfolio_projects')->insert([
                'id'             => $id,
                'user_id'        => (string) Str::uuid(),
                'node_id'        => $node,
                'location_key'   => $key,
                'holder_epoch'   => $epoch,
                'name'           => $name,
                'directory_name' => $name,
                'kind'           => 'plain',
                'first_seen_at'  => $now,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        }

        // Apply a replicated item (via the real datastream:new-block) that
        // sets idA's location_key to the value idB already has (a duplicate).
        $item = json_encode(['tableName' => 'project_portfolio_projects', 'tableData' => [
            'id'           => $idA,
            'node_id'      => self::NODE_A,
            'location_key' => $key,
            'holder_epoch' => 1000,
        ]]);
        $block = ['vout' => [['items' => [['data' => bin2hex($item)]]]]];
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $exit = Artisan::call('datastream:new-block', ['data' => json_encode($block)]);

        $this->assertSame(0, $exit, 'the replicated item applies without error (the location_key index is not unique)');
    }

    // ------------------------------------------------------------------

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
        $user->name = 'Move User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }
}
