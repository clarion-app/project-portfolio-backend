<?php

namespace Tests\Feature\Safety;

use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-S4: symbolic links are never followed and never counted — a link out
 * of the project, a link inside it, and a link loop are all skipped (the
 * check calls lstat only, so the loop is never traversed); and a manifest
 * that is a link is not read.
 */
class SymlinkTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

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

    public function test_links_out_of_inside_and_loops_are_never_followed_or_counted(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/a.txt', 'a');
        // A link out of the project, a link inside it, and a link loop.
        $outside = $this->fixtures->root().'/outside.txt';
        file_put_contents($outside, 'outside');
        $this->fixtures->symlink($dir, 'out-link', $outside);
        $this->fixtures->symlink($dir, 'in-link', $dir.'/a.txt');
        $this->fixtures->symlink($dir, 'loop-a', $dir.'/loop-b');
        $this->fixtures->symlink($dir, 'loop-b', $dir.'/loop-a');
        $this->allowRoots($dir);

        $start = microtime(true);
        $this->addAndCheck($dir);
        $this->assertLessThan(30, microtime(true) - $start, 'a link loop must not hang the check (lstat only, never followed)');

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(1, (int) $row['file_count'], 'the links are never followed or counted (only a.txt is counted)');
    }

    public function test_a_manifest_that_is_a_link_is_not_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $target = $this->fixtures->root().'/composer-target.json';
        file_put_contents($target, json_encode(['name' => 'linked']));
        $this->fixtures->symlink($dir, 'composer.json', $target);
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNull($row['manifest_kind'], 'a manifest that is a link is not read');
        $this->assertCheckCompleted();
    }
}
