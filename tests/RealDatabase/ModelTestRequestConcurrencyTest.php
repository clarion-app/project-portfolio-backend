<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * Two test requests from the same user at the same moment, on MariaDB.
 * The user's one model-test row already exists (an earlier test finished),
 * and another request holds its lock until both requests wait on it. Once it is released, one request queues the
 * new test and the other is told a test is in progress; neither dies.
 */
#[Group('real-db')]
class ModelTestRequestConcurrencyTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        self::useTheDatabaseQueue($app);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->skippedClass) {
            $this->setUpDescribing();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownDescribing();
        parent::tearDown();
    }

    #[Test]
    public function two_test_requests_at_the_same_moment_queue_one_test(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $owner = $this->makeRealUser();
        $this->chosenStandIn($owner, ModelStandIn::ok('Tested.'));
        $serverId = (string) DB::table('llm_servers')->value('id');
        $body = ['server_id' => $serverId, 'model' => 'model-one'];

        // An earlier test, finished: the user's row exists and is not in progress.
        $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/settings/analysis-model/test', $body)
            ->assertStatus(202);
        $this->workTheQueueOnce();
        $this->assertSame(1, DB::table('project_portfolio_model_tests')->count(), 'premise: one test row');
        $this->assertSame('succeeded', DB::table('project_portfolio_model_tests')->value('state'), 'premise: the earlier test finished');
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing queued');

        $dir = $this->tempDir('model-test-requests');
        $pids = [];
        $holding = false;
        try {
            // Another request of the user's holds the row, locked through
            // its node and user (as every test request locks it), so both
            // requests arrive while it is locked and go on the moment it is
            // released: they decide at the same time.
            DB::beginTransaction();
            $holding = true;
            $this->assertNotNull(
                DB::table('project_portfolio_model_tests')
                    ->where('node_id', self::NODE_A)
                    ->where('user_id', (string) $owner->id)
                    ->lockForUpdate()
                    ->first(),
                'premise: the row exists'
            );
            foreach (['first', 'second'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $owner, $body): array {
                    self::awaitGo($dir, $role);
                    $response = $this->actingAs($owner)
                        ->postJson('/api/clarion-app/project-portfolio/settings/analysis-model/test', $body);

                    return ['status' => $response->getStatusCode(), 'reason' => $response->json('reason')];
                });
            }
            $this->releaseWhenReady($dir, array_keys($pids));
            $this->waitUntil(
                static fn (): bool => (int) DB::selectOne(
                    'SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE ?',
                    ['%project_portfolio_model_tests%']
                )->waiting >= 2,
                20,
                'both requests wait for the test row'
            );
            DB::commit();
            $holding = false;

            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, array_keys($pids));
            $answers = [$this->childResult($dir, 'first')['value'], $this->childResult($dir, 'second')['value']];
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        usort($answers, static fn (array $a, array $b): int => $a['status'] <=> $b['status']);
        $this->assertSame(
            [['status' => 202, 'reason' => null], ['status' => 409, 'reason' => 'test_in_progress']],
            $answers,
            'one request queues the test, the other is told one is in progress'
        );
        $this->assertSame(1, DB::table('project_portfolio_model_tests')->count(), 'still one row for the user');
        $this->assertSame('queued', DB::table('project_portfolio_model_tests')->value('state'));
        $this->assertSame(1, DB::table('jobs')->count(), 'one test job queued');
    }
}
