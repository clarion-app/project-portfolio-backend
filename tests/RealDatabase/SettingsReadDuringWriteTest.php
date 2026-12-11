<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ProjectFixtures;

/**
 * A scan reads the node's settings while a change to the allowed locations
 * holds the settings row locked, on MariaDB. The parent locks the row the
 * way a location add does (SELECT … FOR UPDATE as the first read of its
 * transaction) and keeps it; a forked `project-portfolio:scan` checks a due
 * project and writes its result meanwhile, using the saved scan interval.
 * The scan neither waits for the lock nor deadlocks with it, and the add
 * then writes its list and commits.
 */
#[Group('real-db')]
class SettingsReadDuringWriteTest extends RealDatabaseTestCase
{
    use Forks;

    private const API = '/api/clarion-app/project-portfolio';

    private const TABLE = 'project_portfolio_node_settings';

    private ?ProjectFixtures $fixtures = null;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // The add's check runs inline, so the project is checked once before the test's own scan.
        $app['config']->set('queue.default', 'sync');
    }

    protected function tearDown(): void
    {
        $this->fixtures?->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_scan_result_is_written_while_a_location_add_holds_the_settings_row(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $this->fixtures = new ProjectFixtures();
        $code = $this->fixtures->plainDir('code');
        $project = $this->fixtures->plainDir('code/alpha');
        $added = $this->fixtures->plainDir('added');
        $this->app['config']->set('project-portfolio.allowed_roots', '');
        $user = $this->user();

        $this->send($this->actingAs($user)->postJson(self::API.'/settings/node/allowed-locations', ['path' => $code]));
        $this->send($this->actingAs($user)->putJson(self::API.'/settings/node/scan_interval_minutes', ['value' => 45]));
        $created = $this->actingAs($user)->postJson(self::API.'/projects', ['path' => $project]);
        $this->assertSame(201, $created->getStatusCode(), $created->getContent());
        $id = (string) $created->json('id');
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->update([
            'next_check_at'   => Carbon::now()->subHour(),
            'last_checked_at' => Carbon::now()->subHour(),
            'claim_token'     => null,
            'claimed_until'   => null,
        ]);
        $checkedBefore = (string) $this->location($id)->last_checked_at;

        $work = $this->tempDir('settings-read-during-write');
        $pids = [];
        $holding = false;
        try {
            // The add's transaction: the settings row locked by its first read.
            DB::beginTransaction();
            $holding = true;
            $row = DB::table(self::TABLE)->where('node_id', self::NODE_A)->lockForUpdate()->first();
            $this->assertNotNull($row, 'premise: the settings row exists and is locked');

            $pids['scan'] = $this->forkChild($work, 'scan', function () use ($work): array {
                self::awaitGo($work, 'scan');
                $started = microtime(true);
                $exit = Artisan::call('project-portfolio:scan');

                return ['exit' => $exit, 'seconds' => microtime(true) - $started];
            });
            $this->releaseWhenReady($work, ['scan']);

            // Bounded: the scan must finish while the row is still locked.
            $deadline = microtime(true) + 20;
            while ($this->childResult($work, 'scan') === null && microtime(true) < $deadline) {
                usleep(20_000);
            }
            $scan = $this->childResult($work, 'scan');
            $this->assertNotNull($scan, 'the scan finished while the settings row was locked (it did not wait for the lock)');

            // The add goes on: it writes its list and commits.
            $list = json_decode((string) $row->allowed_locations, true);
            $list[] = $added;
            DB::table(self::TABLE)->where('node_id', self::NODE_A)->update([
                'allowed_locations' => json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'changed_at'        => Carbon::now(),
                'updated_at'        => Carbon::now(),
            ]);
            DB::commit();
            $holding = false;

            $this->waitForChildren($pids);
            $pids = [];

            $this->assertTrue($scan['ok'], 'the scan raised nothing (no deadlock or lock wait timeout): '.($scan['error'] ?? ''));
            $this->assertSame(0, $scan['value']['exit'], 'the scan succeeded');
            $this->assertLessThan(15, $scan['value']['seconds'], 'the scan did not wait on the lock');
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($work);
        }

        $location = $this->location($id);
        $this->assertNotSame($checkedBefore, (string) $location->last_checked_at, 'the scan wrote its result');
        $this->assertNull($location->error_code, 'the project was checked clean under the saved location');
        $this->assertSame(
            45 * 60,
            (int) Carbon::parse((string) $location->last_checked_at, 'UTC')->diffInSeconds(Carbon::parse((string) $location->next_check_at, 'UTC'), true),
            'the scan used the saved scan interval it read while the row was locked',
        );
        $saved = json_decode((string) DB::table(self::TABLE)->where('node_id', self::NODE_A)->value('allowed_locations'), true);
        $this->assertSame([$code, $added], $saved, 'the add committed after the scan');
    }

    private function location(string $id): object
    {
        $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
        $this->assertNotNull($row, 'the project\'s location row');

        return $row;
    }

    private function send(\Illuminate\Testing\TestResponse $response): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function user(): User
    {
        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Settings User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }
}
