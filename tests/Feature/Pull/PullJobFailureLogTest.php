<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Pull\PullOutcome;
use ClarionApp\ProjectPortfolio\Pull\Puller;
use ClarionApp\ProjectPortfolio\Pull\PullResultWriter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The pull job's catch-all. Whatever the pull's work throws is logged as
 * one warning naming the exception's class only (never its message, which
 * may carry an address with a password), the job does not fail on the
 * queue, and the lease ends with a result:
 * - thrown before the update began: `pull_failed`;
 * - thrown after the update was marked as begun: what the consistency
 *   check finds decides. The repository still at the old head and clean
 *   is `update_failed`; a lock left in the git directory is
 *   `interrupted`. The job never writes `interrupted` without asking.
 *
 * The throw comes from a `Puller` bound in the container whose `pull()`
 * throws (after marking the update as begun, where the case needs it):
 * the job's catch-all is what is under test. Everything else is real:
 * the sweep, the queue, the claim, the gates, the writer and the check.
 */
class PullJobFailureLogTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const SECRET = 's3cr3tpw';

    private PullRepoBuilder $repos;

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function a_throw_before_the_update_is_logged_by_class_only_and_recorded_as_pull_failed(): void
    {
        [$dir, $id] = $this->cloneWithPushedCommit();
        $from = $this->repos->head($dir);
        $this->bindThrowingPuller(null);

        $at = $this->firstPull();

        $this->assertLoggedOnceByClassOnly();
        $pull = $this->pullColumns($id);
        $this->assertSame('pull_failed', $pull['pull_result']);
        $this->assertSame(self::pullSentence('pull_failed'), $pull['pull_message']);
        $this->assertSame(0, (int) $pull['pull_failures'], 'not a back-off failure');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
        $this->assertLeaseEnded($pull);
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertSame($from, $this->repos->head($dir));
    }

    #[Test]
    public function a_throw_after_the_update_began_with_the_repository_still_at_its_head_is_update_failed(): void
    {
        [$dir, $id, $new] = $this->cloneWithPushedCommit();
        $from = $this->repos->head($dir);
        $this->bindThrowingPuller(static function (string $nodeId, string $projectId, string $attemptId) use ($from, $new): void {
            PullResultWriter::markUpdating($nodeId, $projectId, $attemptId, $from, $new);
        });

        $this->firstPull();

        $this->assertLoggedOnceByClassOnly();
        $pull = $this->pullColumns($id);
        $this->assertSame('update_failed', $pull['pull_result'], 'the consistency check found the repository at its old head, consistent');
        $fixed = substr(self::pullSentence('update_failed'), 0, -strlen('{git}'));
        $this->assertStringStartsWith(rtrim($fixed), $pull['pull_message']);
        $this->assertStringNotContainsString(self::SECRET, (string) $pull['pull_message'], 'the exception\'s text is not git\'s text');
        $this->assertNull($pull['pull_interrupted_at'], 'not interrupted: nothing of the update was applied');
        $this->assertNull($pull['pull_update_from']);
        $this->assertLeaseEnded($pull);
        $this->assertSame($from, $this->repos->head($dir));
    }

    #[Test]
    public function a_throw_after_the_update_began_with_a_lock_left_is_interrupted(): void
    {
        [$dir, $id, $new] = $this->cloneWithPushedCommit();
        $from = $this->repos->head($dir);
        $this->bindThrowingPuller(static function (string $nodeId, string $projectId, string $attemptId) use ($dir, $from, $new): void {
            PullResultWriter::markUpdating($nodeId, $projectId, $attemptId, $from, $new);
            file_put_contents($dir.'/.git/index.lock', '');
        });

        $at = $this->firstPull();

        $this->assertLoggedOnceByClassOnly();
        $pull = $this->pullColumns($id);
        $this->assertSame('interrupted', $pull['pull_result'], 'the consistency check found a lock left');
        $this->assertSame(self::pullSentence('interrupted'), $pull['pull_message']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_interrupted_at'])->toDateTimeString());
        $this->assertSame($from, $pull['pull_update_from']);
        $this->assertSame($new, $pull['pull_update_to']);
        $this->assertLeaseEnded($pull);
        $this->assertFileExists($dir.'/.git/index.lock', 'Clarion removes no lock');
    }

    // ------------------------------------------------------------------

    /**
     * Bind a Puller whose pull() runs $before (node, project, attempt),
     * when given, then throws a RuntimeException whose message carries
     * an address with a password.
     */
    private function bindThrowingPuller(?\Closure $before): void
    {
        $this->app->bind(Puller::class, static function ($app, array $parameters) use ($before): Puller {
            return new class($parameters['nodeId'], $parameters['projectId'], $parameters['attemptId'], $parameters['row'], $before) extends Puller {
                public function __construct(
                    private string $node,
                    private string $project,
                    private string $attempt,
                    ProjectLocation $row,
                    private ?\Closure $before,
                ) {
                    parent::__construct($node, $project, $attempt, $row);
                }

                public function pull(): PullOutcome
                {
                    if ($this->before !== null) {
                        ($this->before)($this->node, $this->project, $this->attempt);
                    }

                    throw new RuntimeException('could not reach https://user:'.PullJobFailureLogTest::secret().'@example.test/repo.git');
                }
            };
        });
    }

    public static function secret(): string
    {
        return self::SECRET;
    }

    private function assertLoggedOnceByClassOnly(): void
    {
        $warnings = array_values(array_filter(
            $this->logged,
            static fn (array $entry): bool => $entry['message'] === 'project-portfolio: a pull failed',
        ));
        $this->assertCount(1, $warnings, 'one warning for the failed pull');
        $this->assertSame('warning', $warnings[0]['level']);
        $this->assertSame(['exception' => RuntimeException::class], $warnings[0]['context'], 'the class name only');
        foreach ($this->logged as $entry) {
            $this->assertStringNotContainsString(self::SECRET, $entry['message'].' '.json_encode($entry['context']), 'no log line carries the exception\'s text');
        }
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'the job did not fail on the queue');
        $this->assertSame(0, DB::table('jobs')->count(), 'the job is gone from the queue');
    }

    private function assertLeaseEnded(array $pull): void
    {
        $this->assertNull($pull['pull_attempt_id'], 'the attempt is cleared');
        $this->assertNull($pull['pull_until'], 'the lease is cleared');
        $this->assertNull($pull['pull_phase']);
        $this->assertNull($pull['pull_queued_token']);
    }

    /** @return array{0: string, 1: string, 2: string} dir, project id, the commit waiting on the remote (fetched into the tracking ref) */
    private function cloneWithPushedCommit(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $new = $this->repos->pushCommits($this->repos->pusher($bare), 1, ['README.md' => "pushed\n"]);
        // The commit is in the repository (as after the pull's own fetch),
        // so the consistency check can compare the two heads.
        $fetched = $this->repos->plainGit($dir, ['fetch', '-q', 'origin']);
        $this->assertSame(0, $fetched->getExitCode(), 'premise: '.$fetched->getErrorOutput());

        return [$dir, $this->addPullRepo($this->repos, $dir), $new];
    }
}
