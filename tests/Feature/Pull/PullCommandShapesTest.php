<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Every process a real pull starts, seen by the logging wrappers
 * (`timeout-logging` as the timeout program, `git-logging` as git): each
 * runs under `timeout --kill-after=5 <s>`, each git call is one of the
 * pull's shapes (the reads and checks before the update, the filter-driver
 * enumeration, `check-attr` and the consistency check's `diff`), there is
 * exactly one fetch and one merge, and `safe.directory` is never set. The
 * sweep itself starts no process.
 */
class PullCommandShapesTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    /** The fetch's options. */
    private const FETCH_OPTIONS = [
        '--porcelain', '--verbose', '--no-tags', '--refmap=', '--no-prune', '--no-prune-tags', '--no-recurse-submodules',
        '--no-write-fetch-head', '--no-auto-gc', '--no-auto-maintenance', '--no-write-commit-graph',
        '--upload-pack=git-upload-pack',
    ];

    /** The merge's arguments before the object id. */
    private const MERGE_OPTIONS = [
        '--ff-only', '--no-verify', '--no-edit', '--no-stat', '--no-log', '--no-autostash',
        '--no-verify-signatures', '--no-overwrite-ignore', '--quiet',
    ];

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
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
    public function every_process_of_a_pull_is_a_named_shape_under_timeout(): void
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($this->repos->pusher($remote), 2);
        $id = $this->addPullRepo($this->repos, $dir);

        $git = $this->repos->gitLogging($dir);
        $this->repos->timeoutLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));

        // The sweeps alone start no process at all.
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
        $this->pullSweep();
        Carbon::setTestNow(Carbon::now('UTC')->addMinutes(61));
        $this->pullSweep();
        $this->assertSame([], $this->gitLog($dir, allowEmpty: true), 'the sweep starts no git process');
        $this->assertSame([], $this->repos->timeoutLog($dir), 'the sweep starts no process');

        $this->workUntilEmpty();

        $this->assertSame($new, $this->repos->head($dir), 'premise: the pull fast-forwarded');
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);

        $timed = $this->repos->timeoutLog($dir);
        $entries = $this->gitLog($dir);
        $this->assertNotSame([], $timed);
        $this->assertCount(count($entries), $timed, 'every git process was started by timeout');
        foreach ($timed as $line) {
            $this->assertMatchesRegularExpression(
                '/^pid: \d+ args: --kill-after=5 (\d+) '.preg_quote($git, '/').' --no-pager /',
                $line,
                'timeout --kill-after=5 <s> <git> --no-pager …'
            );
            preg_match('/args: --kill-after=5 (\d+) /', $line, $m);
            $this->assertGreaterThanOrEqual(1, (int) $m[1]);
            $this->assertLessThanOrEqual(55, (int) $m[1], 'no process outlives the pull\'s limit');
        }

        $subcommands = [];
        foreach ($entries as $entry) {
            $args = explode(' ', $entry['args']);
            $this->assertStringNotContainsString('safe.directory', $entry['args'], 'safe.directory is never set');
            $this->assertStringNotContainsString('credential.', $entry['args'], 'no credential setting in argv');
            [$sub, $rest] = $this->split($args);
            $subcommands[] = $sub;
            $this->assertTrue($this->isNamedShape($sub, $rest), 'a named pull shape: '.$sub.' '.implode(' ', $rest));
        }

        $this->assertSame(1, count(array_keys($subcommands, 'fetch', true)), 'exactly one fetch');
        $this->assertSame(1, count(array_keys($subcommands, 'merge', true)), 'exactly one merge');
        $this->assertLessThan(array_search('merge', $subcommands, true), array_search('fetch', $subcommands, true), 'the fetch comes before the merge');
    }

    /**
     * The subcommand and its arguments in a logged git argv (after
     * `--no-pager`, `--git-dir=`, `--work-tree=` and the `-c` pairs).
     *
     * @return array{0: string, 1: list<string>}
     */
    private function split(array $args): array
    {
        $skip = false;
        foreach ($args as $i => $arg) {
            if ($skip) {
                $skip = false;
                continue;
            }
            if ($arg === '-c') {
                $skip = true;
                continue;
            }
            if (str_starts_with($arg, '-')) {
                continue;
            }

            return [$arg, array_slice($args, $i + 1)];
        }

        return ['', []];
    }

    /** Whether $sub $rest is one of the pull's documented git calls. */
    private function isNamedShape(string $sub, array $rest): bool
    {
        $oid = '[0-9a-f]{40}(?:[0-9a-f]{24})?';
        $line = implode(' ', $rest);

        return match ($sub) {
            'rev-parse' => in_array($line, [
                '--path-format=absolute --show-toplevel --git-dir --git-common-dir',
                '--verify --quiet HEAD^{commit}',
                '--verify --quiet refs/remotes/origin/main^{commit}',
            ], true),
            'count-objects' => $line === '-v',
            'config' => $line === '--get remote.origin.url'
                || preg_match('/^--includes --name-only --get-regexp \S+$/', $line) === 1,
            'symbolic-ref' => $line === '-q HEAD',
            'for-each-ref' => $line === '--format=%(upstream)%00%(upstream:remotename)%00%(upstream:remoteref) refs/heads/main',
            'ls-remote' => $line === '--get-url origin',
            'fetch' => count($rest) === count(self::FETCH_OPTIONS) + 2
                && array_slice($rest, -2) === ['origin', '+refs/heads/main:refs/remotes/origin/main']
                && $this->sameSet(array_slice($rest, 0, -2), self::FETCH_OPTIONS),
            'rev-list' => preg_match('/^--left-right --count '.$oid.'\.\.\.'.$oid.'$/', $line) === 1,
            'merge-base' => preg_match('/^--is-ancestor '.$oid.' '.$oid.'$/', $line) === 1,
            'diff' => preg_match('/^--name-(status|only) --no-renames -z --no-ext-diff --no-textconv '.$oid.' '.$oid.'$/', $line) === 1,
            'status' => $line === '--porcelain=v2 -z --untracked-files=no --ignore-submodules=all --no-renames',
            'check-attr' => preg_match('/^(--source='.$oid.' )?-z --stdin filter$/', $line) === 1,
            'merge' => array_slice($rest, 0, -1) === self::MERGE_OPTIONS && preg_match('/^'.$oid.'$/', (string) end($rest)) === 1,
            default => false,
        };
    }

    private function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
