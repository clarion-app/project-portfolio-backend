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
 * Q-R4: two forked processes add the same path at once — one project, one
 * location row, the other already_added (the (node_id, path_hash) unique
 * violation is caught). The duplicate rule is a row lock on the real engine,
 * which SQLite ignores.
 */
#[Group('real-db')]
class AddRaceTest extends RealDatabaseTestCase
{
    use Forks;

    #[Test]
    public function two_adds_of_the_same_path_at_once_yield_one_project_and_one_refusal(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $user = new User();
        $user->id = (string) Str::uuid();
        $user->name = 'Race User';
        $user->email = Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        $fixtures = new ProjectFixtures();
        $dir = $fixtures->plainDir('code');
        $this->app['config']->set('project-portfolio.allowed_roots', $dir);

        $url = '/api/clarion-app/project-portfolio/projects';
        $workDir = $this->tempDir('add-race');

        try {
            $pids = [];
            foreach (['first', 'second'] as $role) {
                $pids[$role] = $this->forkChild($workDir, $role, function () use ($user, $dir, $url, $workDir, $role) {
                    self::awaitGo($workDir, $role);

                    $response = $this->actingAs($user)->post($url, ['path' => $dir]);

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
        $this->assertSame([201, 422], $statuses, 'one add succeeds, the other is refused');

        $reasons = [$first['value']['reason'], $second['value']['reason']];
        $this->assertContains('already_added', $reasons, 'the loser is refused already_added');

        $this->assertSame(1, DB::table('project_portfolio_projects')->count(), 'one project');
        $this->assertSame(1, DB::table('project_portfolio_locations')->count(), 'one location row');
    }
}
