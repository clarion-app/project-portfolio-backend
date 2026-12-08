<?php

namespace Tests\Unit\Git;

use ClarionApp\ProjectPortfolio\Git\StatusParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ProjectFixtures;

/**
 * `StatusParser` turns `status --porcelain=v2 --branch -z` output — produced
 * here by the real git on fixture repositories — into the facts a check
 * needs: the branch, the HEAD oid (or `(initial)`), whether HEAD is
 * detached, the upstream (if any), the ahead/behind counts (if there is an
 * upstream), and the status entries.
 */
class StatusParserTest extends TestCase
{
    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
    }

    public function test_a_clean_repository_parses_to_branch_oid_and_no_entries(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $oid = $this->git($dir, ['rev-parse', 'HEAD']);

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertSame('main', $parsed['branch']);
        $this->assertSame($oid, $parsed['oid']);
        $this->assertFalse($parsed['detached']);
        $this->assertNull($parsed['upstream']);
        $this->assertNull($parsed['ahead']);
        $this->assertNull($parsed['behind']);
        $this->assertSame([], $parsed['entries']);
    }

    public function test_modified_staged_and_untracked_entries_parse_to_their_types_and_paths(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        file_put_contents($dir.'/README.md', "modified\n"); // work-tree modified (not staged)
        file_put_contents($dir.'/staged.txt', 'staged');
        $this->git($dir, ['add', 'staged.txt']); // staged
        file_put_contents($dir.'/untracked.txt', 'untracked'); // untracked

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertSame('main', $parsed['branch']);
        $this->assertCount(3, $parsed['entries']);
        $this->assertEntry($parsed, 'README.md', worktree: 'M');
        $this->assertEntry($parsed, 'staged.txt', staged: 'A');
        $this->assertUntracked($parsed, 'untracked.txt');
    }

    public function test_a_renamed_file_with_no_renames_shows_as_a_removal_and_an_untracked(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        rename($dir.'/README.md', $dir.'/renamed.md'); // a work-tree rename

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        // --no-renames: the rename is a removal of the old path plus the new
        // path (untracked), not a rename entry.
        $this->assertEntry($parsed, 'README.md', worktree: 'D');
        $this->assertUntracked($parsed, 'renamed.md');
    }

    public function test_an_unmerged_file_parses_to_an_unmerged_entry(): void
    {
        $dir = $this->makeConflict();

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertUnmerged($parsed, 'conflict.txt');
    }

    public function test_a_detached_head_parses_to_detached_with_no_branch(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        file_put_contents($dir.'/second.txt', 'second');
        $this->fixtures->commit($dir, 'second');
        $this->fixtures->detach($dir, $this->git($dir, ['rev-parse', 'HEAD']));

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertNull($parsed['branch']);
        $this->assertTrue($parsed['detached']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $parsed['oid']);
    }

    public function test_an_initial_repository_parses_to_no_oid(): void
    {
        $dir = $this->fixtures->plainDir('empty-repo');
        $this->git($dir, ['init', '-b', 'main']); // no commits

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertNull($parsed['oid'], '(initial) has no oid');
        $this->assertSame('main', $parsed['branch'], 'the unborn branch keeps its name (DM: null only when detached or plain)');
        $this->assertFalse($parsed['detached'], 'an unborn branch is not detached');
    }

    public function test_an_upstream_with_ahead_and_behind_parses_to_the_counts(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->fixtures->bareRemoteWithUpstream($dir); // push -u sets the upstream
        // Two local commits ahead of the upstream.
        file_put_contents($dir.'/ahead1.txt', 'ahead-1');
        $this->fixtures->commit($dir, 'ahead-1');
        file_put_contents($dir.'/ahead2.txt', 'ahead-2');
        $this->fixtures->commit($dir, 'ahead-2');

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertNotNull($parsed['upstream']);
        $this->assertSame(2, $parsed['ahead']);
        $this->assertSame(0, $parsed['behind']);
    }

    public function test_a_repository_with_no_upstream_parses_to_null_counts(): void
    {
        $dir = $this->fixtures->gitRepo('repo'); // no remote, no upstream

        $parsed = (new StatusParser())->parse($this->porcelain($dir));

        $this->assertNull($parsed['upstream']);
        $this->assertNull($parsed['ahead']);
        $this->assertNull($parsed['behind']);
    }

    // ------------------------------------------------------------------

    /** Run the allowlisted status command with the real git and return its raw output. */
    private function porcelain(string $dir): string
    {
        $process = new Process(
            ['git', 'status', '--porcelain=v2', '--branch', '-z', '--ignore-submodules=all', '--no-renames', '--untracked-files=normal'],
            $dir,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(60);
        $process->mustRun();

        return $process->getOutput();
    }

    private function git(string $cwd, array $args): string
    {
        $process = new Process(
            array_merge(['git'], $args),
            $cwd,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(60);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** A repository with a real merge conflict on conflict.txt. */
    private function makeConflict(): string
    {
        $dir = $this->fixtures->gitRepo('conflict', 'conflict.txt', "base\n");
        $this->git($dir, ['checkout', '-b', 'feature']);
        file_put_contents($dir.'/conflict.txt', "feature\n");
        $this->fixtures->commit($dir, 'feature change');
        $this->git($dir, ['checkout', 'main']);
        file_put_contents($dir.'/conflict.txt', "main\n");
        $this->fixtures->commit($dir, 'main change');
        // A real merge conflict (the merge fails and leaves the file unmerged).
        $process = new Process(
            ['git', 'merge', 'feature'],
            $dir,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(60);
        $process->run(); // expected to fail (the conflict)

        return $dir;
    }

    private function assertEntry(array $parsed, string $path, ?string $staged = null, ?string $worktree = null): void
    {
        foreach ($parsed['entries'] as $entry) {
            if ($entry['path'] === $path && ($entry['type'] === '1' || $entry['type'] === '2')) {
                if ($staged !== null) {
                    $this->assertSame($staged, $entry['staged'], "staged flag for {$path}");
                }
                if ($worktree !== null) {
                    $this->assertSame($worktree, $entry['worktree'], "work-tree flag for {$path}");
                }

                return;
            }
        }
        $this->fail("no ordinary/rename entry for {$path}");
    }

    private function assertUntracked(array $parsed, string $path): void
    {
        foreach ($parsed['entries'] as $entry) {
            if ($entry['path'] === $path && $entry['type'] === '?') {
                return;
            }
        }
        $this->fail("no untracked entry for {$path}");
    }

    private function assertUnmerged(array $parsed, string $path): void
    {
        foreach ($parsed['entries'] as $entry) {
            if ($entry['path'] === $path && $entry['type'] === 'u') {
                $this->addToAssertionCount(1); // found: the assertion held
                return;
            }
        }
        $this->fail("no unmerged entry for {$path}");
    }
}
