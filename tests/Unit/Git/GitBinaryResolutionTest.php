<?php

namespace Tests\Unit\Git;

use ClarionApp\ProjectPortfolio\Git\GitRunner;
use PHPUnit\Framework\TestCase;

/**
 * FR-022 hardening: a bare `git_binary` is resolved over the absolute PATH
 * entries only. Git runs with the project as its working directory, so a
 * `.`, empty or relative PATH entry would otherwise run a `git` file that
 * lives inside the project.
 */
class GitBinaryResolutionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pp-resolve-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', 0700, true);
        file_put_contents($this->dir.'/bin/git', "#!/bin/sh\n");
        chmod($this->dir.'/bin/git', 0700);
    }

    protected function tearDown(): void
    {
        unlink($this->dir.'/bin/git');
        rmdir($this->dir.'/bin');
        rmdir($this->dir);
    }

    public function test_dot_empty_and_relative_entries_are_skipped(): void
    {
        $cwd = getcwd();
        chdir($this->dir); // so "bin" and "." would find a git here
        try {
            $this->assertNull(GitRunner::resolveBinary('git', '.:bin::./bin'), 'no absolute entry has git');
            $this->assertSame($this->dir.'/bin/git', GitRunner::resolveBinary('git', 'bin:.::'.$this->dir.'/bin'), 'the absolute entry is used');
        } finally {
            chdir($cwd);
        }
    }

    public function test_a_binary_given_as_a_path_is_kept_when_it_exists(): void
    {
        $this->assertSame($this->dir.'/bin/git', GitRunner::resolveBinary($this->dir.'/bin/git', ''));
        $this->assertNull(GitRunner::resolveBinary($this->dir.'/bin/nope', '/usr/bin'));
    }
}
