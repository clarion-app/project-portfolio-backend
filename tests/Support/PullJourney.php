<?php

namespace Tests\Support;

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
}
