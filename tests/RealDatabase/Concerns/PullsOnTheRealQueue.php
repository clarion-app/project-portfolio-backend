<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;

/**
 * Pulls on MariaDB the way a node runs them: git projects (a clone of a
 * local bare remote, and a second clone that pushes) added over HTTP and
 * checked through the database queue, the `project-portfolio:pull` sweep
 * and Pull now (over HTTP) in the parent, and the pull jobs worked by
 * forked `queue:work --once` workers on their own connections.
 *
 * For a RealDatabaseTestCase that also uses Forks and
 * DescribesOnTheRealQueue (the queue, failed-job and user tables, the
 * forked workers' loop): the class calls useTheDatabaseQueue() from
 * getEnvironmentSetUp() with the `retry_after` it wants, setUpDescribing()
 * then setUpPulling() from setUp(), and tearDownPulling() then
 * tearDownDescribing() from tearDown().
 *
 * Every repository lives under the PullRepoBuilder's run root; every pull
 * reads a temporary account home (never the developer's own git config,
 * helpers or keys) and never sees the developer's ssh agent.
 */
trait PullsOnTheRealQueue
{
    private ?PullRepoBuilder $pullRepos = null;

    /** Process lines naming the run root that were still there at teardown. */
    private array $pullLeftOver = [];

    protected function setUpPulling(): void
    {
        $this->pullRepos = new PullRepoBuilder();
        $home = $this->pullRepos->root().'/pull-home-'.bin2hex(random_bytes(4));
        mkdir($home.'/.config/git', 0700, true);
        file_put_contents($home.'/.gitconfig', '');
        $this->app['config']->set('project-portfolio.pull_home', $home);
        $this->app['config']->set('project-portfolio.pull_use_ssh_agent', false);
        $this->app['config']->set(
            'project-portfolio.allowed_roots',
            $this->describeFixtures->root().':'.$this->pullRepos->root(),
        );
    }

    /** Clean up the run root; afterwards no git, ssh, timeout or setsid process may name it. */
    protected function tearDownPulling(): void
    {
        if ($this->pullRepos === null) {
            return;
        }
        $root = $this->pullRepos->root();
        $deadline = microtime(true) + 30;
        while (StandInProcess::leftOver($root) !== [] && microtime(true) < $deadline) {
            usleep(100_000);
        }
        $this->pullLeftOver = StandInProcess::leftOver($root);
        $this->pullRepos->cleanup();
        $this->pullRepos = null;
    }

    /** After tearDownPulling(): no process naming the run root was left. */
    protected function assertNoProcessLeft(): void
    {
        $this->assertSame([], $this->pullLeftOver, 'no git, ssh, timeout or setsid process naming the run root is left');
    }

    protected function repos(): PullRepoBuilder
    {
        $this->assertNotNull($this->pullRepos, 'setUpPulling() ran');

        return $this->pullRepos;
    }

    /**
     * A clone `<name>` of a fresh bare remote (its README.md carries
     * $readme when given, committed and pushed before the clone), a
     * second clone that pushes, and the project: added over HTTP by
     * $owner and checked through the queue. Returns [dir, id, pusher].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function pullableProject(string $name, User $owner, ?string $readme = null): array
    {
        $repos = $this->repos();
        $bare = $repos->bareRemote($name.'-remote');
        $pusher = $repos->pusher($bare, $name.'-pusher');
        if ($readme !== null) {
            $repos->pushCommits($pusher, 1, ['README.md' => $readme]);
        }
        $dir = $repos->clone($bare, $name);

        $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $id = (string) $response->json('id');
        $this->workTheQueueOnce();
        $this->assertSame('git', DB::table('project_portfolio_projects')->where('id', $id)->value('kind'), 'premise: the check found a git repository');

        return [$dir, $id, $pusher];
    }

    /** One `project-portfolio:pull` sweep in this process; it exits 0. */
    protected function pullSweep(): void
    {
        $this->assertSame(0, Artisan::call('project-portfolio:pull'), 'the pull sweep exits 0');
    }

    /** POST /projects/{id}/pull as $owner; returns the status. */
    protected function pullNow(string $projectId, User $owner): int
    {
        return $this->actingAs($owner)
            ->postJson('/api/clarion-app/project-portfolio/projects/'.$projectId.'/pull')
            ->status();
    }

    /**
     * This node's location row of $projectId (fails when there is none).
     *
     * @return array<string, mixed>
     */
    protected function pullRow(string $projectId): array
    {
        $row = DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $projectId)
            ->first();
        $this->assertNotNull($row, "a location row of {$projectId}");

        return (array) $row;
    }

    /**
     * Fork $count workers on the database queue, whose `retry_after` the
     * class configured as $retryAfter, and release them together. Each
     * runs `queue:work --once` again and again until "{$dir}/stop" exists
     * (or $seconds pass), logging to "{$dir}/events" every job it starts,
     * finishes or fails (worker, job id, attempts, class, the pull job's
     * project and token, epoch time) and every log message (level,
     * message, context). $inChild, when given, runs in each child first
     * (with its role), before the go.
     *
     * @return array<string, int> role => pid
     */
    protected function forkPullWorkers(string $dir, int $count, int $retryAfter, float $seconds = 80, string $prefix = 'worker', ?callable $inChild = null): array
    {
        $this->assertSame($retryAfter, (int) config('queue.connections.database.retry_after'), 'premise: the queue hands a reserved job out again after retry_after');

        $pids = [];
        for ($i = 1; $i <= $count; $i++) {
            $role = $prefix.'-'.$i;
            $pids[$role] = $this->forkChild($dir, $role, static function () use ($dir, $role, $seconds, $inChild): int {
                $job = static function (string $event, $job) use ($dir, $role): void {
                    $payload = $job->payload();
                    $command = null;
                    try {
                        $command = unserialize((string) ($payload['data']['command'] ?? ''));
                    } catch (\Throwable) {
                    }
                    self::logLine("{$dir}/events", (string) json_encode([
                        'event'    => $event,
                        'worker'   => $role,
                        'job'      => (string) $job->getJobId(),
                        'attempts' => $job->attempts(),
                        'class'    => (string) ($payload['displayName'] ?? ''),
                        'project'  => is_object($command) && property_exists($command, 'projectId') ? $command->projectId : null,
                        'token'    => is_object($command) && property_exists($command, 'token') ? $command->token : null,
                        'at'       => microtime(true),
                    ]));
                };
                Event::listen(JobProcessing::class, static fn (JobProcessing $e) => $job('processing', $e->job));
                Event::listen(JobProcessed::class, static fn (JobProcessed $e) => $job('processed', $e->job));
                Event::listen(JobFailed::class, static fn (JobFailed $e) => $job('failed', $e->job));
                Event::listen(MessageLogged::class, static function (MessageLogged $e) use ($dir, $role): void {
                    $context = $e->context;
                    if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
                        $context['exception'] = get_class($context['exception']).': '.strtok($context['exception']->getMessage(), "\n");
                    }
                    self::logLine("{$dir}/events", (string) json_encode([
                        'event'   => 'log',
                        'worker'  => $role,
                        'level'   => $e->level,
                        'message' => $e->message,
                        'context' => $context,
                        'at'      => microtime(true),
                    ]));
                });
                if ($inChild !== null) {
                    $inChild($role);
                }
                self::awaitGo($dir, $role);

                $rounds = 0;
                $deadline = microtime(true) + $seconds;
                while (!is_file("{$dir}/stop") && microtime(true) < $deadline) {
                    self::workOnce();
                    $rounds++;
                    usleep(20_000);
                }

                return $rounds;
            });
        }
        @unlink("{$dir}/go");
        $this->releaseWhenReady($dir, array_keys($pids));

        return $pids;
    }

    /** Stop the forked workers (each finishes its current job) and reap them. */
    protected function stopWorkers(string $dir, array $pids): void
    {
        touch("{$dir}/stop");
        $this->waitForChildren($pids);
        @unlink("{$dir}/stop");
    }

    /**
     * Wait (bounded) until the queue is empty and no pull lease is live
     * on this node: every queued pull has run to its end.
     */
    protected function drainPulls(float $seconds, string $what = 'the queue is empty and no pull runs'): void
    {
        $this->waitUntil(
            static fn (): bool => DB::table('jobs')->count() === 0
                && !DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->whereNotNull('pull_attempt_id')->exists(),
            $seconds,
            $what,
        );
    }

    /** @return list<array<string, mixed>> everything the forked workers logged to "{$dir}/events" */
    protected static function workerEvents(string $dir): array
    {
        return array_map(static fn (string $line): array => (array) json_decode($line, true), self::readLines("{$dir}/events"));
    }

    /**
     * The pull jobs' runs the workers logged: for each start, the worker,
     * job id, attempts, project, token, start and end (null when it never
     * ended: the worker was killed or stopped).
     *
     * @return list<array{worker: string, job: string, attempts: int, project: ?string, token: ?string, start: float, end: ?float, ended: ?string}>
     */
    protected static function pullJobRuns(string $dir): array
    {
        $runs = [];
        foreach (self::workerEvents($dir) as $event) {
            if (!str_ends_with((string) ($event['class'] ?? ''), 'PullProjectJob')) {
                continue;
            }
            $key = $event['worker'].'|'.$event['job'].'|'.$event['attempts'];
            if ($event['event'] === 'processing') {
                $runs[$key] = [
                    'worker'   => (string) $event['worker'],
                    'job'      => (string) $event['job'],
                    'attempts' => (int) $event['attempts'],
                    'project'  => $event['project'],
                    'token'    => $event['token'],
                    'start'    => (float) $event['at'],
                    'end'      => null,
                    'ended'    => null,
                ];
            } elseif (isset($runs[$key])) {
                $runs[$key]['end'] = (float) $event['at'];
                $runs[$key]['ended'] = (string) $event['event'];
            }
        }

        return array_values($runs);
    }

    /**
     * Nothing went wrong in the workers: no message at warning level or
     * above (a failed pull or model attempt, a job exception), no deadlock
     * (1213) or snapshot conflict (1020) anywhere, and no row in
     * failed_jobs except, when $redeliveryAllowed, Laravel's
     * max-attempts row of a job handed out again.
     */
    protected function assertNothingWentWrong(string $dir, bool $redeliveryAllowed = false): void
    {
        $bad = [];
        foreach (self::workerEvents($dir) as $event) {
            if (($event['event'] ?? '') !== 'log') {
                continue;
            }
            $text = (string) $event['message'].' '.json_encode($event['context'] ?? []);
            $maxAttempts = str_contains($text, 'MaxAttemptsExceededException');
            if ($redeliveryAllowed && $maxAttempts) {
                continue;
            }
            if (in_array($event['level'], ['warning', 'error', 'critical', 'alert', 'emergency'], true)
                || str_contains($text, '1213') || str_contains($text, '1020')) {
                $bad[] = $event['worker'].' '.$event['level'].': '.$text;
            }
        }
        $this->assertSame([], $bad, 'nothing was logged at warning level or above, and no 1213 or 1020');

        $failed = DB::table('failed_jobs')->pluck('exception')->map(static fn ($e): string => (string) strtok((string) $e, "\n"))->all();
        if ($redeliveryAllowed) {
            $failed = array_values(array_filter($failed, static fn (string $e): bool => !str_contains($e, 'MaxAttemptsExceededException')));
        }
        $this->assertSame([], $failed, 'no job failed'.($redeliveryAllowed ? ' (except a re-delivery past its tries)' : ''));
    }

    /**
     * The fetches git-slow-fetch timed in $dir: [start, end] (epoch
     * seconds; end null when the fetch never ended), in start order.
     *
     * @return list<array{0: float, 1: ?float}>
     */
    protected function fetchIntervals(string $dir): array
    {
        $byPid = [];
        foreach ($this->repos()->slowFetchLog($dir) as $line) {
            [$what, $at, $pid] = array_pad(explode(' ', $line), 3, '');
            if ($what === 'start') {
                $byPid[$pid] = [(float) $at, null];
            } elseif ($what === 'end' && isset($byPid[$pid])) {
                $byPid[$pid][1] = (float) $at;
            }
        }
        $intervals = array_values($byPid);
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $intervals;
    }

    /**
     * No two of $intervals overlap in time (each starts after the one
     * before it ended).
     *
     * @param list<array{0: float, 1: ?float}> $intervals
     */
    protected function assertIntervalsApart(array $intervals, string $what): void
    {
        for ($i = 1, $n = count($intervals); $i < $n; $i++) {
            $this->assertNotNull($intervals[$i - 1][1], "{$what}: every one ended");
            $this->assertGreaterThanOrEqual($intervals[$i - 1][1], $intervals[$i][0], "{$what}: none starts before the one before it has ended");
        }
    }
}
