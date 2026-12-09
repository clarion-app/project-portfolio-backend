<?php

namespace Tests\Feature\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\TestCase;

/**
 * PullSnapshot's two comparisons tell a fetch apart from everything else.
 * Every change below is made with plain git (or the file system) by the
 * test: each one fails assertUnchangedBeyondFetch(), and a real plain fetch
 * of the one tracking ref passes it while failing assertUnchanged().
 */
class PullSnapshotSelfTest extends TestCase
{
    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
    }

    protected function tearDown(): void
    {
        $this->repos->cleanup();
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function changes(): array
    {
        return [
            'a local branch move'                  => ['branch'],
            'an index change'                      => ['index'],
            'an ORIG_HEAD change'                  => ['orig_head'],
            'a stash'                              => ['stash'],
            'a config change'                      => ['config'],
            'a hook change'                        => ['hook'],
            "an ignored file's change"             => ['ignored'],
            'a refs/remotes/origin/HEAD creation'  => ['remote_head'],
            'a FETCH_HEAD written'                 => ['fetch_head'],
            'a mode change of a tracked file'      => ['mode'],
        ];
    }

    #[Test]
    #[DataProvider('changes')]
    public function each_change_beyond_a_fetch_is_detected(string $change): void
    {
        [$dir] = $this->cloneWithPushedCommit();
        if ($change === 'ignored') {
            file_put_contents($dir.'/.git/info/exclude', "debug.log\n", FILE_APPEND);
            file_put_contents($dir.'/debug.log', "before\n");
        }
        if ($change === 'remote_head') {
            $this->git($dir, ['update-ref', '--no-deref', '-d', 'refs/remotes/origin/HEAD']);
        }
        $before = PullSnapshot::take($dir);

        match ($change) {
            'branch'      => $this->git($dir, ['commit', '-q', '--allow-empty', '-m', 'moved']),
            'index'       => $this->git($dir, ['update-index', '--chmod=+x', 'README.md']),
            'orig_head'   => file_put_contents($dir.'/.git/ORIG_HEAD', $this->git($dir, ['rev-parse', 'HEAD'])."\n"),
            'stash'       => $this->stash($dir),
            'config'      => $this->git($dir, ['config', 'user.name', 'Changed']),
            'hook'        => file_put_contents($dir.'/.git/hooks/post-merge', "#!/bin/sh\n"),
            'ignored'     => file_put_contents($dir.'/debug.log', "after\n"),
            'remote_head' => $this->git($dir, ['symbolic-ref', 'refs/remotes/origin/HEAD', 'refs/remotes/origin/main']),
            'fetch_head'  => $this->git($dir, ['fetch', '-q', 'origin', '+refs/heads/main:refs/remotes/origin/main']),
            'mode'        => chmod($dir.'/README.md', 0600),
        };

        $this->assertNotSame([], PullSnapshot::beyondFetch($before, 'origin', 'main'), "premise: {$change} differs beyond the fetch");
        $this->assertFailsWith(
            fn () => PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main'),
            "{$change} fails assertUnchangedBeyondFetch()",
        );
    }

    #[Test]
    public function a_real_fetch_of_the_tracking_ref_passes_beyond_fetch_and_fails_unchanged(): void
    {
        [$dir, $new] = $this->cloneWithPushedCommit();
        $before = PullSnapshot::take($dir);

        $this->git($dir, ['fetch', '-q', 'origin', '+refs/heads/main:refs/remotes/origin/main', '--no-write-fetch-head']);
        $this->assertSame($new, $this->git($dir, ['rev-parse', 'refs/remotes/origin/main']), 'premise: the fetch moved the tracking ref');

        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertFailsWith(
            fn () => PullSnapshot::assertUnchanged($before),
            'a fetch fails assertUnchanged()',
        );
    }

    #[Test]
    public function a_fetch_into_a_packed_tracking_ref_passes_beyond_fetch(): void
    {
        [$dir, $new] = $this->cloneWithPushedCommit();
        $this->git($dir, ['pack-refs', '--all']);
        $this->assertFileDoesNotExist($dir.'/.git/refs/remotes/origin/main', 'premise: the tracking ref is packed');
        $before = PullSnapshot::take($dir);

        $this->git($dir, ['fetch', '-q', 'origin', '+refs/heads/main:refs/remotes/origin/main', '--no-write-fetch-head']);
        $this->assertSame($new, $this->git($dir, ['rev-parse', 'refs/remotes/origin/main']));

        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
    }

    #[Test]
    public function nothing_changed_passes_both(): void
    {
        [$dir] = $this->cloneWithPushedCommit();
        $before = PullSnapshot::take($dir);

        PullSnapshot::assertUnchanged($before);
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string} the clone and the pushed head waiting on its remote */
    private function cloneWithPushedCommit(): array
    {
        $remote = $this->repos->bareRemote();
        $pusher = $this->repos->pusher($remote);
        $dir = $this->repos->clone($remote);
        $new = $this->repos->pushCommits($pusher, 1, ['README.md' => "pushed\n"]);

        return [$dir, $new];
    }

    private function stash(string $dir): string
    {
        file_put_contents($dir.'/README.md', "stashed change\n");

        return $this->git($dir, ['stash', '-q']);
    }

    private function assertFailsWith(callable $assertion, string $message): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($message.': the assertion passed');
    }

    /** Plain git run by the test (hooks off, no user config); its trimmed output. */
    private function git(string $dir, array $args): string
    {
        $process = new Process(array_merge(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'gc.auto=0', '-c', 'maintenance.auto=false'], $args), $dir, PullRepoBuilder::WITHOUT_INHERITED + [
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME'     => 'Test',
            'GIT_AUTHOR_EMAIL'    => 'test@example.test',
            'GIT_COMMITTER_NAME'  => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.test',
        ]);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
