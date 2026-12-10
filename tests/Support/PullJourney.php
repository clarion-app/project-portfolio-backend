<?php

namespace Tests\Support;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Describe\Concerns\DescribeJourney;

/**
 * The pull journeys, driven the way production drives them: the
 * `project-portfolio:pull` sweep through Artisan, every job through the
 * database queue (`queue:work --once`), and the result read back over HTTP.
 * Built on the scan and description helpers, which it does not redefine:
 * DescribeJourney (scanAt, shownProject, listedProjects, workUntilEmpty) and
 * ScanChecks (add, addAndCheck, projectRow, locationRow).
 *
 * A class using this trait also uses `Tests\Feature\Scan\Concerns\ScanChecks`
 * (as DescribeJourney requires), and in its tearDown calls stopStandIns()
 * and the PullRepoBuilder's cleanup().
 */
trait PullJourney
{
    use DescribeJourney;

    /** The pull columns of a location row, in order. */
    protected static function pullColumnNames(): array
    {
        return [
            'pull_enabled',
            'pull_next_at',
            'pull_requested_at',
            'pull_queued_token',
            'pull_queued_at',
            'pull_attempt_id',
            'pull_started_at',
            'pull_until',
            'pull_phase',
            'pull_update_from',
            'pull_update_to',
            'pull_result',
            'pull_message',
            'pull_result_at',
            'pull_commits',
            'pull_ahead',
            'pull_behind',
            'pull_fetched_at',
            'pull_failures',
            'pull_remote_key',
            'pull_interrupted_at',
        ];
    }

    /** One `project-portfolio:pull` sweep; it always exits 0. Returns its output. */
    protected function pullSweep(): string
    {
        $exit = Artisan::call('project-portfolio:pull');
        $this->assertSame(0, $exit, 'the pull sweep exits 0');

        return trim(Artisan::output());
    }

    /** One pull sweep, then the queue worked until it is empty. Returns the number of jobs worked. */
    protected function pullAndWork(int $maxJobs = 60): int
    {
        $this->pullSweep();

        return $this->workUntilEmpty($maxJobs);
    }

    /**
     * The pull columns of $nodeId's location row of $projectId; fails when
     * there is no row unless $allowEmpty (then null).
     *
     * @return array<string, mixed>|null
     */
    protected function pullColumns(string $projectId, string $nodeId = self::NODE_A, bool $allowEmpty = false): ?array
    {
        $row = DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->first(self::pullColumnNames());

        if ($row === null) {
            if (!$allowEmpty) {
                $this->fail("no location row of {$projectId} on {$nodeId}");
            }

            return null;
        }

        return (array) $row;
    }

    /** The `pull` object of GET /projects/{id} as the project's owner. */
    protected function shownPull(string $projectId): ?array
    {
        $shown = $this->shownProject($projectId);
        $this->assertArrayHasKey('pull', $shown, 'the Project resource has a pull key');

        return $shown['pull'];
    }

    /**
     * The entries the `git-logging` wrapper wrote for processes started in
     * $dir: one per process, its arguments (`args`) and its environment
     * (`env`, name => value). Fails when there are none unless $allowEmpty.
     *
     * @return list<array{args: string, env: array<string, string>}>
     */
    protected function gitLog(string $dir, bool $allowEmpty = false): array
    {
        $file = '/tmp/pp-git-logging-'.substr(hash('sha256', $dir), 0, 20).'.log';
        $entries = [];
        $current = null;
        foreach (explode("\n", (string) @file_get_contents($file)) as $line) {
            if (str_starts_with($line, 'args: ')) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = ['args' => substr($line, 6), 'env' => []];
                continue;
            }
            if ($current !== null && $line !== '' && str_contains($line, '=')) {
                [$name, $value] = explode('=', $line, 2);
                $current['env'][$name] = $value;
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        if ($entries === [] && !$allowEmpty) {
            $this->fail("the git-logging wrapper logged nothing for {$dir}");
        }

        return $entries;
    }

    /**
     * A temporary home for the account with an empty `.gitconfig`, set as
     * `project-portfolio.pull_home`, so a pull never reads the developer's
     * own git config, credential helpers, ssh keys or known hosts. Removed
     * with $builder's run root. Returns it.
     */
    protected function usePullHome(PullRepoBuilder $builder): string
    {
        $home = $builder->root().'/pull-home-'.bin2hex(random_bytes(4));
        mkdir($home.'/.config/git', 0700, true);
        file_put_contents($home.'/.gitconfig', '');
        config(['project-portfolio.pull_home' => $home]);

        return $home;
    }

    /**
     * The fixed sentences of the pull's result codes, as the API documents
     * them, written out here so a test compares with the documented text,
     * never with the code under test. `{n}`, `{m}`, `{op}`, `{names}` and `{git}`
     * are left in place.
     *
     * @return array<string, string>
     */
    protected static function pullSentences(): array
    {
        return [
            'pulled'                => 'Pulled {n} commit(s) from its upstream.',
            'up_to_date'            => 'Up to date with its upstream.',
            'ahead'                 => 'Ahead of its upstream by {m} (local commits not pushed). Nothing to pull.',
            'diverged'              => 'Diverged from its upstream: behind {n}, ahead {m}. It needs you: Clarion only fast-forwards.',
            'uncommitted_in_way'    => 'Not pulled: uncommitted changes to files the update would change are in the way: {names}.',
            'local_file_in_way'     => 'Not pulled: a local file that is not committed is in the way of a file the update would create: {names}.',
            'filtered_files'        => 'Not pulled: the update changes files that use a content filter (such as Git LFS), and Clarion does not run filters.',
            'no_upstream'           => 'Not pulled: no upstream branch is set for the current branch.',
            'no_remote'             => 'Not pulled: this repository has no remote.',
            'detached'              => 'Not pulled: the head is detached, so there is no branch to update.',
            'unborn'                => 'Not pulled: the branch has no commits yet.',
            'operation_in_progress' => 'Not pulled: a {op} is in progress in this repository.',
            'upstream_gone'         => 'Not pulled: the upstream branch no longer exists on the remote.',
            'shallow'               => 'Not pulled: the shallow history does not reach the update, and Clarion does not fetch more history.',
            'outside_allowed'       => 'Not pulled: the project path lies outside the locations this node allows.',
            'git_outside_allowed'   => 'Not pulled: this repository\'s data lies outside the allowed locations.',
            'relocated'             => 'Not pulled: the project directory was moved or replaced by a link.',
            'directory_missing'     => 'Not pulled: the directory is missing.',
            'unreadable'            => 'Not pulled: that directory cannot be read. The operating system account that runs Clarion\'s background work needs read access to it.',
            'not_writable'          => 'Not pulled: the account Clarion\'s background work runs as cannot write to this directory. A person must give that account write access on this node.',
            'unsafe_config'         => 'Not pulled: this repository\'s own git settings name a remote helper, a partial clone, a bundle address, or network or credential settings, which Clarion will not use. A person must remove them on this node.',
            'other_owner'           => 'Not pulled: git refuses this repository because it belongs to another account. A person must resolve the ownership on this node; Clarion does not override git\'s check.',
            'unsupported_remote'    => 'Not pulled: the remote\'s address type is not supported. Clarion pulls over https, http, ssh, git, or from a path inside the allowed locations.',
            'git_missing'           => 'Not pulled: a program pulling needs (git, timeout, setsid or ssh) is not available on this node.',
            'credentials_missing'   => 'Not pulled: the remote asked for credentials, and the background account has none it can use without a prompt. A person must set up non-interactive git credentials for that account.',
            'credentials_refused'   => 'Not pulled: the remote refused the background account\'s credentials. A person must set up working non-interactive credentials for that account.',
            'ssh_key_refused'       => 'Not pulled: the remote refused the background account\'s ssh key. A person must give that account a key the remote accepts that needs no passphrase prompt (for example one held by its ssh agent).',
            'unknown_host_key'      => 'Not pulled: the remote\'s host key is not known to the background account. A person must add it to that account\'s known hosts; Clarion never accepts one itself.',
            'unreachable'           => 'Not pulled: the remote could not be reached.',
            'remote_timeout'        => 'Not pulled: the remote did not answer in time.',
            'remote_not_found'      => 'Not pulled: the remote repository was not found, or the background account may not read it.',
            'fetch_failed'          => 'Not pulled: the fetch failed: {git}',
            'pull_failed'           => 'Not pulled: the pull could not be completed. Nothing was changed.',
            'stopped'               => 'Not pulled: pulling was switched off, or the project paused, moved or removed, before the update.',
            'update_failed'         => 'Not pulled: git could not fast-forward the branch, and nothing was changed: {git}',
            'busy'                  => 'Not pulled: another git program was working on this repository. Clarion tries again at the next interval.',
            'changed_meanwhile'     => 'Not pulled: the branch changed while Clarion was checking it. It tries again at the next interval.',
            'interrupted'           => 'The last pull was interrupted while it updated the branch or files. The repository may need your attention; Clarion will not pull it until it is consistent again.',
        ];
    }

    /** The documented sentence of $code with $values filled in. */
    protected static function pullSentence(string $code, array $values = []): string
    {
        $replace = [];
        foreach ($values as $key => $value) {
            $replace['{'.$key.'}'] = (string) $value;
        }

        return strtr(self::pullSentences()[$code], $replace);
    }

    /**
     * The settings every pull test starts from: a temporary account home
     * (usePullHome()) and the worker's ssh agent withheld, so a test pull
     * never sees the developer's own agent. Returns the home.
     */
    protected function usePullDefaults(PullRepoBuilder $builder): string
    {
        config(['project-portfolio.pull_use_ssh_agent' => false]);

        return $this->usePullHome($builder);
    }

    /**
     * Allow $builder's run root, add $dir through POST /projects as $owner
     * (or a fresh user) and run its queued first check. Returns the project id.
     */
    protected function addPullRepo(PullRepoBuilder $builder, string $dir, ?User $owner = null): string
    {
        $this->allowRoots($builder->root());

        return $this->addAndCheck($dir, $owner);
    }

    /**
     * Move the clock $minutes on (default: past the 60-minute pull
     * interval, so a project whose pull time was seeded or set by its last
     * pull is due), run one pull sweep and work the queue until it is
     * empty. Returns the time the pull ran at.
     */
    protected function pullAfter(int $minutes = 61): Carbon
    {
        $at = Carbon::now('UTC')->addMinutes($minutes)->startOfSecond();
        Carbon::setTestNow($at);
        $this->pullAndWork();

        return $at;
    }

    /**
     * The first pull of freshly added projects: one sweep at the current
     * time (it spreads their first pull times over the interval), then
     * pullAfter(). Returns the time the pull ran at.
     */
    protected function firstPull(): Carbon
    {
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();

        return $this->pullAfter();
    }

    /**
     * Like firstPull(), but the due pull is only queued, not worked: one
     * sweep at the current time, the clock moved past the interval, one
     * more sweep. Asserts that exactly one job waits on the queue and
     * returns the time it was queued at.
     */
    protected function queueFirstPull(): Carbon
    {
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        $at = Carbon::now('UTC')->addMinutes(61)->startOfSecond();
        Carbon::setTestNow($at);
        $this->pullSweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: the sweep queued one pull job');

        return $at;
    }

    /**
     * Run $action once, inside the next pull of $projectId, at the first
     * query after its lease is live (its `pull_until` lies in the future)
     * that runs outside a transaction. The fast suite's in-memory database
     * cannot be reached from another process, so this is where "while a
     * pull holds the project" happens here; the real-engine tests fork
     * workers instead.
     *
     * The returned object's `ran` is true once $action has run, and
     * `error` holds the class and message of anything it threw (the job
     * would otherwise swallow it).
     */
    protected function duringThePull(string $projectId, callable $action): \stdClass
    {
        $state = new \stdClass();
        $state->armed = true;
        $state->busy = false;
        $state->ran = false;
        $state->error = null;

        DB::listen(static function () use ($state, $projectId, $action): void {
            if (! $state->armed || $state->busy || DB::transactionLevel() > 0) {
                return;
            }
            $state->busy = true;
            try {
                $until = DB::table('project_portfolio_locations')
                    ->where('node_id', (string) config('clarion.node_id'))
                    ->where('project_id', $projectId)
                    ->value('pull_until');
                if ($until === null || ! Carbon::parse($until)->greaterThan(Carbon::now())) {
                    return;
                }
                $state->armed = false;
                try {
                    $action();
                } catch (\Throwable $e) {
                    $state->error = $e::class.': '.$e->getMessage();
                }
                $state->ran = true;
            } finally {
                $state->busy = false;
            }
        });

        return $state;
    }

    /**
     * Run $action once, inside the next pull of the project in $dir, once
     * its fetch has started (the `git-slow-fetch` wrapper, set up by the
     * caller with $builder->slowFetch($dir, …), logged the start): just
     * before the first query the pull makes after that, outside a
     * transaction. That query is the pull's own gate read before the
     * update, so whatever $action changes is what the gate sees. The fast
     * suite's in-memory database cannot be reached from the fetch's own
     * process, so this is the nearest point to "while the fetch runs".
     *
     * Returns the same state object as duringThePull().
     */
    protected function afterTheFetchStarts(PullRepoBuilder $builder, string $dir, callable $action): \stdClass
    {
        $state = new \stdClass();
        $state->armed = true;
        $state->busy = false;
        $state->ran = false;
        $state->error = null;

        DB::connection()->beforeExecuting(static function () use ($state, $builder, $dir, $action): void {
            if (! $state->armed || $state->busy || DB::transactionLevel() > 0) {
                return;
            }
            if ($builder->slowFetchLog($dir) === []) {
                return;
            }
            $state->busy = true;
            $state->armed = false;
            try {
                $action();
            } catch (\Throwable $e) {
                $state->error = $e::class.': '.$e->getMessage();
            }
            $state->ran = true;
            $state->busy = false;
        });

        return $state;
    }

    /** The user who owns $projectId. */
    protected function ownerOf(string $projectId): User
    {
        $owner = User::find(DB::table('project_portfolio_projects')->where('id', $projectId)->value('user_id'));
        $this->assertNotNull($owner, 'the owner exists');

        return $owner;
    }

    /** PUT /projects/{id}/pulling as the owner (or $as), unchecked. */
    protected function putPulling(string $projectId, mixed $enabled, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->ownerOf($projectId))
            ->putJson($this->api('/projects/'.$projectId.'/pulling'), ['enabled' => $enabled]);
    }

    /** POST /projects/{id}/pull (Pull now) as the owner (or $as), unchecked. */
    protected function postPullNow(string $projectId, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->ownerOf($projectId))
            ->postJson($this->api('/projects/'.$projectId.'/pull'));
    }

    /** PUT /projects/{id}/pulling as the owner, which must answer 200 with the switch as asked. */
    protected function switchPulling(string $projectId, bool $enabled): array
    {
        $response = $this->putPulling($projectId, $enabled);
        $response->assertStatus(200);
        $this->assertSame($enabled, $response->json('pull.enabled'), 'the resource shows the switch as set');

        return $response->json();
    }

    /** The jobs waiting on the database queue that are pull jobs. */
    protected function queuedPullJobs(): int
    {
        return count(array_filter(
            $this->queuedJobPayloads(),
            static fn (array $payload): bool => str_ends_with((string) ($payload['displayName'] ?? ''), 'PullProjectJob'),
        ));
    }

    /** The action given to duringThePull() ran, and threw nothing. */
    protected function assertRanDuringThePull(\stdClass $state): void
    {
        $this->assertNull($state->error, 'the action during the pull threw');
        $this->assertTrue($state->ran, 'premise: the action ran while the pull held its lease');
    }

    /**
     * The git subcommand of each process the `git-logging` wrapper logged
     * for $dir, in order (the first argument after `-c` pairs and options).
     *
     * @return list<string>
     */
    protected function gitSubcommands(string $dir, bool $allowEmpty = false): array
    {
        return array_map(
            static fn (array $entry): string => self::subcommandOf(explode(' ', $entry['args'])),
            $this->gitLog($dir, $allowEmpty),
        );
    }

    /**
     * The git argv (after the git binary) of each process `timeout-logging`
     * logged for $dir: its lines read "pid: <pid> args: --kill-after=5 <s>
     * <git> <git's arguments>".
     *
     * @return list<list<string>>
     */
    protected static function timedGitArgs(PullRepoBuilder $builder, string $dir): array
    {
        $all = [];
        foreach ($builder->timeoutLog($dir) as $line) {
            $args = preg_replace('/^pid: \d+ args: /', '', $line);
            $all[] = array_slice(explode(' ', (string) $args), 3);
        }

        return $all;
    }

    /** The subcommand in a git argv: the first argument after `-c` pairs and options. */
    protected static function subcommandOf(array $args): string
    {
        $skip = false;
        foreach ($args as $arg) {
            if ($skip) {
                $skip = false;
                continue;
            }
            if ($arg === '-c') {
                $skip = true;
                continue;
            }
            if ($arg === '' || str_starts_with($arg, '-')) {
                continue;
            }

            return $arg;
        }

        return '';
    }
}
