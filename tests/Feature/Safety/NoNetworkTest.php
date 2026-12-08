<?php

namespace Tests\Feature\Safety;

use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-S5 (runner level): a repository whose upstream is an unreachable URL and
 * a partial clone with a missing blob — the allowlisted calls complete or
 * fail with `git_failed`, nothing is contacted, and `protocol.allow=never`
 * is in effect (no transport is attempted). Extended in T053: the add plus
 * the queued check.
 */
class NoNetworkTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    /** A per-call bound (seconds): a call that contacts the network would hang past it. */
    private const CALL_BOUND_SECONDS = 15;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_calls_on_a_repository_with_an_unreachable_upstream_complete_without_contacting_it(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        // An upstream at an unreachable URL: a naive git would try to contact it.
        $this->git($dir, ['remote', 'add', 'origin', 'https://nonexistent-clarion-test.invalid/repo.git']);
        $this->allow($dir);
        config(['project-portfolio.git_binary' => 'git']);

        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        $this->boundedCall(fn () => $runner->status($dir, $repo));
        $this->boundedCall(fn () => $runner->lastCommit($dir, $repo));
        $this->boundedCall(fn () => $runner->commitCount($dir, $repo, 1750000000));
        $this->boundedCall(fn () => $runner->lsFiles($dir, $repo, ['**/vendor/**']));
    }

    public function test_a_partial_clone_with_a_missing_blob_completes_or_fails_git_failed_without_a_lazy_fetch(): void
    {
        $remote = $this->fixtures->gitRepo('remote-src', 'blob.txt', 'blob-content');
        $bare = $this->fixtures->root().'/remote-bare';
        $this->git($this->fixtures->root(), ['init', '--bare', $bare]);
        $this->git($remote, ['remote', 'add', 'origin', $bare]);
        $this->git($remote, ['push', 'origin', 'HEAD']);

        // A partial clone (blob:none): the blob is not downloaded.
        $dir = $this->fixtures->root().'/partial';
        $clone = new Process(['git', 'clone', '--filter=blob:none', $bare, $dir], $this->fixtures->root(), ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
        $clone->setTimeout(120);
        $clone->mustRun();
        $this->allow($dir);
        config(['project-portfolio.git_binary' => 'git']);

        $runner = new GitRunner();
        $repo = $runner->detect($dir);
        // A status on the partial clone must not trigger a lazy fetch of the
        // missing blob (protocol.allow=never refuses the transport).
        $this->boundedCall(fn () => $runner->status($dir, $repo));
    }

    // ------------------------------------------------------------------
    // T053: the add plus the queued check, the real scan path.

    public function test_the_add_and_the_queued_check_on_a_repository_with_an_unreachable_upstream_complete_without_contacting_it(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        // An upstream at an unreachable URL: a naive git would try to contact it.
        $this->git($dir, ['remote', 'add', 'origin', 'https://nonexistent-clarion-test.invalid/repo.git']);
        $this->allowRoots($dir);

        $this->add($dir);
        $start = microtime(true);
        $this->workQueueOnce();
        $this->assertLessThan(self::CALL_BOUND_SECONDS, microtime(true) - $start, 'the check must not contact the network (it would hang past the bound)');

        $row = $this->locationRow($this->lastProjectId);
        $this->assertNotNull($row['last_checked_at'], 'the check must complete');
        $this->assertNull($row['error_code'], 'an unreachable upstream must not fail the check (no transport is attempted)');
    }

    public function test_the_add_and_the_queued_check_on_a_partial_clone_with_a_missing_blob_complete_or_fail_git_failed_without_a_lazy_fetch(): void
    {
        $remote = $this->fixtures->gitRepo('remote-src', 'blob.txt', 'blob-content');
        $bare = $this->fixtures->root().'/remote-bare';
        $this->git($this->fixtures->root(), ['init', '--bare', $bare]);
        $this->git($remote, ['remote', 'add', 'origin', $bare]);
        $this->git($remote, ['push', 'origin', 'HEAD']);

        // A partial clone (blob:none): the blob is not downloaded.
        $dir = $this->fixtures->root().'/partial';
        $clone = new Process(['git', 'clone', '--filter=blob:none', $bare, $dir], $this->fixtures->root(), ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
        $clone->setTimeout(120);
        $clone->mustRun();
        $this->allowRoots($dir);

        $this->add($dir);
        $start = microtime(true);
        $this->workQueueOnce();
        $this->assertLessThan(self::CALL_BOUND_SECONDS, microtime(true) - $start, 'the check must not contact the network (it would hang past the bound)');

        $row = $this->locationRow($this->lastProjectId);
        $this->assertNotNull($row['last_checked_at'], 'the check must complete');
        $this->assertContains($row['error_code'], [null, 'git_failed'], 'a partial clone completes or fails git_failed (a lazy fetch would hang, not fail)');
    }

    // ------------------------------------------------------------------

    /**
     * Run $call, allowing it to complete or to fail with `git_failed` (the
     * bounded, expected outcome), but not to hang past the bound (a network
     * contact) or to fail with any other code.
     */
    private function boundedCall(callable $call): void
    {
        $start = microtime(true);
        try {
            $call();
        } catch (GitFailure $e) {
            $this->assertSame('git_failed', $e->code(), 'a bounded call may only fail with git_failed (a network contact would hang, not fail)');
        }
        $this->assertLessThan(self::CALL_BOUND_SECONDS, microtime(true) - $start, 'the call must not contact the network (it would hang past the bound)');
    }

    private function allow(string ...$dirs): void
    {
        config(['project-portfolio.allowed_roots' => implode(':', $dirs)]);
    }

    private function git(string $cwd, array $args): string
    {
        $process = new Process(
            array_merge(['git'], $args),
            $cwd,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(120);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
