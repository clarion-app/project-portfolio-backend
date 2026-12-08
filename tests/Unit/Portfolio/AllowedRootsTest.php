<?php

namespace Tests\Unit\Portfolio;

use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DM (U3): allowed_roots is a colon-separated list of directories, each
 * resolved with realpath (which leaves no trailing slash; the root
 * directory stays /). Non-existent and relative entries are ignored.
 * contains() is true for a path equal to, or beneath, a root — including
 * through a symlinked root — and false for a sibling that merely shares a
 * prefix. An entry of / allows the whole disk.
 */
class AllowedRootsTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/project-portfolio-tests/'.bin2hex(random_bytes(8));
        mkdir($this->base.'/code/inner', 0755, true);
        mkdir($this->base.'/code-old', 0755, true);
        symlink($this->base.'/code', $this->base.'/link');
    }

    #[After]
    protected function cleanUp(): void
    {
        $this->removeTree($this->base);
    }

    private function removeTree(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $path) {
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    #[Test]
    public function each_existing_entry_is_realpath_resolved_and_the_others_are_ignored(): void
    {
        $this->allowRoots($this->base.'/code', $this->base.'/missing', 'no-such-relative-dir-xyz');

        $this->assertSame([$this->base.'/code'], AllowedRoots::resolved());
    }

    #[Test]
    public function no_entries_means_no_roots(): void
    {
        $this->allowRoots();

        $this->assertSame([], AllowedRoots::resolved());
    }

    #[Test]
    public function contains_is_true_for_the_root_and_for_paths_beneath_it(): void
    {
        $this->allowRoots($this->base.'/code');

        $this->assertTrue(AllowedRoots::contains($this->base.'/code'));
        $this->assertTrue(AllowedRoots::contains($this->base.'/code/inner'));
    }

    #[Test]
    public function contains_is_false_for_a_sibling_that_shares_a_prefix(): void
    {
        $this->allowRoots($this->base.'/code');

        $this->assertFalse(AllowedRoots::contains($this->base.'/code-old'));
        $this->assertFalse(AllowedRoots::contains($this->base.'/code-old/x'));
    }

    #[Test]
    public function a_path_beneath_a_symlinked_root_is_allowed(): void
    {
        $this->allowRoots($this->base.'/link');

        $this->assertSame([$this->base.'/code'], AllowedRoots::resolved(), 'the symlink resolves to the real directory');
        $this->assertTrue(AllowedRoots::contains($this->base.'/code/inner'));
    }

    #[Test]
    public function the_root_slash_contains_every_absolute_path(): void
    {
        $this->allowRoots('/');

        $this->assertTrue(AllowedRoots::contains('/etc'));
        $this->assertTrue(AllowedRoots::contains($this->base.'/code'));
    }

    #[Test]
    public function a_trailing_slash_entry_is_equivalent_to_no_slash(): void
    {
        $this->allowRoots($this->base.'/code/');

        $this->assertSame([$this->base.'/code'], AllowedRoots::resolved());
        $this->assertTrue(AllowedRoots::contains($this->base.'/code/inner'));
    }
}
