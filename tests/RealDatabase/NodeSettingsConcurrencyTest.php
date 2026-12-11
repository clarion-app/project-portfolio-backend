<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * Node settings changed at the same moment by several processes, on
 * MariaDB, through HTTP: every change is kept, and no lock conflict
 * (1213 deadlock, 1020 changed record) reaches a caller.
 *
 * Each process waits at a barrier and sends its request when released.
 * Where the node's row already exists, the parent holds that row locked
 * until every request is waiting on it, so the changes really meet at
 * the row; on a node with no row yet, they meet creating it.
 */
#[Group('real-db')]
class NodeSettingsConcurrencyTest extends RealDatabaseTestCase
{
    use Forks;

    private const API = '/api/clarion-app/project-portfolio';

    private const TABLE = 'project_portfolio_node_settings';

    /** One scalar setting per process, each with the value it saves. */
    private const SAVES = [
        'pull_enabled'          => false,
        'pull_interval_minutes' => 120,
        'scan_interval_minutes' => 30,
        'requests_per_run'      => 4,
        'requests_per_day'      => 44,
    ];

    private ?ProjectFixtures $fixtures = null;

    /** Whether every request was seen waiting on the held row (set by race()). */
    private bool $metAtTheRow = false;

    protected function tearDown(): void
    {
        $this->fixtures?->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function five_processes_saving_different_settings_at_once_are_all_kept(): void
    {
        $this->assertReady();
        $this->requireForks();
        $this->createTheRow();

        $results = $this->race($this->saveEach(), holdTheRow: true);

        foreach (self::SAVES as $setting => $value) {
            $this->assertSame(200, $results[$setting]['status'], "{$setting}: ".json_encode($results[$setting]));
        }
        $this->assertTrue($this->metAtTheRow, 'premise: all five saves waited on the row together');
        $this->assertAllSaved();
    }

    #[Test]
    public function five_first_saves_on_a_node_with_no_row_yet_are_all_kept(): void
    {
        $this->assertReady();
        $this->requireForks();
        $this->assertSame(0, DB::table(self::TABLE)->count(), 'premise: the node has no settings row');

        $results = $this->race($this->saveEach(), holdTheRow: false);

        foreach (self::SAVES as $setting => $value) {
            $this->assertSame(200, $results[$setting]['status'], "{$setting}: ".json_encode($results[$setting]));
        }
        $this->assertSame(1, DB::table(self::TABLE)->count(), 'one row for the node');
        $this->assertAllSaved();
    }

    #[Test]
    public function a_scalar_save_racing_a_location_add_keeps_both(): void
    {
        $this->assertReady();
        $this->requireForks();
        $this->fixtures = new ProjectFixtures();
        $code = $this->fixtures->plainDir('code');
        $this->app['config']->set('project-portfolio.allowed_roots', '');
        $this->createTheRow();

        $results = $this->race([
            'save' => fn (User $user): array => $this->answer($this->actingAs($user)->putJson(self::API.'/settings/node/scan_interval_minutes', ['value' => 30])),
            'add'  => fn (User $user): array => $this->answer($this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => $code])),
        ], holdTheRow: true);

        $this->assertSame(200, $results['save']['status'], 'save: '.json_encode($results['save']));
        $this->assertSame(200, $results['add']['status'], 'add: '.json_encode($results['add']));
        $this->assertTrue($this->metAtTheRow, 'premise: the save and the add waited on the row together');
        $row = DB::table(self::TABLE)->where('node_id', self::NODE_A)->first();
        $this->assertSame(30, (int) $row->scan_interval_minutes, 'the save is kept');
        $this->assertSame([$code], json_decode((string) $row->allowed_locations, true), 'the add is kept');
    }

    #[Test]
    public function two_processes_adding_different_locations_at_once_both_keep_their_location(): void
    {
        $this->assertReady();
        $this->requireForks();
        $this->fixtures = new ProjectFixtures();
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $this->app['config']->set('project-portfolio.allowed_roots', '');
        $this->createTheRow();

        $results = $this->race([
            'first'  => fn (User $user): array => $this->answer($this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => $a])),
            'second' => fn (User $user): array => $this->answer($this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => $b])),
        ], holdTheRow: true);

        $this->assertSame(200, $results['first']['status'], 'first: '.json_encode($results['first']));
        $this->assertSame(200, $results['second']['status'], 'second: '.json_encode($results['second']));
        $this->assertTrue($this->metAtTheRow, 'premise: both adds waited on the row together');
        $saved = json_decode((string) DB::table(self::TABLE)->where('node_id', self::NODE_A)->value('allowed_locations'), true);
        $this->assertCount(2, $saved, 'the second add started from the first one\'s list');
        $this->assertEqualsCanonicalizing([$a, $b], $saved, 'both locations are kept');
    }

    #[Test]
    public function a_first_add_and_a_first_removal_at_once_both_apply_over_the_configured_list(): void
    {
        $this->assertReady();
        $this->requireForks();
        $this->fixtures = new ProjectFixtures();
        $a = $this->fixtures->plainDir('a');
        $b = $this->fixtures->plainDir('b');
        $c = $this->fixtures->plainDir('c');
        $this->app['config']->set('project-portfolio.allowed_roots', "{$a}:{$b}");
        $this->createTheRow();

        $results = $this->race([
            'add'    => fn (User $user): array => $this->answer($this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => $c])),
            'remove' => fn (User $user): array => $this->answer($this->actingAs($user)->deleteJson(self::API.'/settings/node/allowed-locations/'.hash('sha256', $a))),
        ], holdTheRow: true);

        $this->assertSame(200, $results['add']['status'], 'add: '.json_encode($results['add']));
        $this->assertSame(200, $results['remove']['status'], 'remove: '.json_encode($results['remove']));
        $this->assertTrue($this->metAtTheRow, 'premise: the add and the removal waited on the row together');
        $saved = json_decode((string) DB::table(self::TABLE)->where('node_id', self::NODE_A)->value('allowed_locations'), true);
        $this->assertSame([$b, $c], $saved, 'the configured list, without the removed entry, with the added one');
    }

    // ------------------------------------------------------------------

    private function requireForks(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }
    }

    /** The node's row, created the way the settings create it: once, all NULL, before any change. */
    private function createTheRow(): void
    {
        DB::table(self::TABLE)->insert(['node_id' => self::NODE_A]);
    }

    /** @return array<string, callable(User): array> one PUT per scalar setting */
    private function saveEach(): array
    {
        $work = [];
        foreach (self::SAVES as $setting => $value) {
            $work[$setting] = fn (User $user): array => $this->answer(
                $this->actingAs($user)->putJson(self::API.'/settings/node/'.$setting, ['value' => $value])
            );
        }

        return $work;
    }

    private function answer(\Illuminate\Testing\TestResponse $response): array
    {
        return ['status' => $response->getStatusCode(), 'reason' => $response->json('reason'), 'message' => $response->json('message')];
    }

    /**
     * Fork one process per role, release them together and collect their
     * answers. With $holdTheRow the parent locks the node's row first and
     * keeps it until the requests wait on it (bounded), then commits.
     *
     * @param array<string, callable(User): array> $work
     * @return array<string, array{status: int, reason: ?string, message: ?string}>
     */
    private function race(array $work, bool $holdTheRow): array
    {
        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Settings User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        $dir = $this->tempDir('node-settings-race');
        $pids = [];
        $holding = false;
        try {
            if ($holdTheRow) {
                DB::beginTransaction();
                $holding = true;
                $this->assertNotNull(
                    DB::table(self::TABLE)->where('node_id', self::NODE_A)->lockForUpdate()->first(),
                    'premise: the row exists'
                );
            }
            foreach ($work as $role => $send) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $send, $user): array {
                    self::awaitGo($dir, $role);

                    return $send($user);
                });
            }
            $this->releaseWhenReady($dir, array_keys($pids));
            if ($holdTheRow) {
                $this->metAtTheRow = $this->waitForWaiters(count($pids), 10.0);
                DB::commit();
                $holding = false;
            }
            $this->waitForChildren($pids);

            $results = [];
            foreach (array_keys($pids) as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertNotNull($result, "{$role} finished");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $results[$role] = $result['value'];
            }

            return $results;
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    /** Wait (bounded, never failing) until $count other connections run a statement on the settings table. */
    private function waitForWaiters(int $count, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $waiting = (int) DB::selectOne(
                'SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE ?',
                ['%'.self::TABLE.'%']
            )->waiting;
            if ($waiting >= $count) {
                return true;
            }
            usleep(20_000);
        }

        return false;
    }

    private function assertAllSaved(): void
    {
        $row = DB::table(self::TABLE)->where('node_id', self::NODE_A)->first();
        $this->assertNotNull($row, 'the node has its row');
        $this->assertSame(0, (int) $row->pull_enabled, 'pulling saved off is kept');
        foreach (['pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day'] as $setting) {
            $this->assertSame(self::SAVES[$setting], (int) $row->{$setting}, "{$setting} is kept");
        }

        $user = new User();
        $user->id = (string) Str::uuid();
        $body = $this->actingAs($user)->getJson(self::API.'/settings/node')->assertStatus(200)->json();
        foreach (self::SAVES as $setting => $value) {
            $this->assertSame(['value' => $value, 'source' => 'settings'], array_intersect_key($body[$setting], ['value' => 1, 'source' => 1]), $setting);
        }
    }
}
