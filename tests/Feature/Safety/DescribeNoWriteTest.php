<?php

namespace Tests\Feature\Safety;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\DirectorySnapshot;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Describing a project writes nothing in it: the `DirectorySnapshot`
 * (every entry, `.git` included) of a dirty git repository with a stale
 * index and of a plain directory is identical before the scan and after a
 * description run that described one and failed on the other.
 */
class DescribeNoWriteTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_scan_a_description_and_a_failed_description_write_nothing_in_the_projects(): void
    {
        $repo = $this->fixtures->gitRepo('repo', 'README.md', "The finch tool.\n");
        file_put_contents($repo.'/composer.json', '{"name":"acme/finch"}');
        $this->fixtures->commit($repo, 'Add the manifest');
        // A dirty work tree whose index is stale: an un-hardened git status
        // would rewrite the index.
        file_put_contents($repo.'/README.md', "The finch tool, edited.\n");
        $plain = $this->fixtures->plainDir('plain');
        file_put_contents($plain.'/README.md', "A plain project.\n");
        usleep(1100000);

        $before = ['repo' => new DirectorySnapshot($repo), 'plain' => new DirectorySnapshot($plain)];

        $start = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($start);
        $repoId = $this->addAndCheck($repo);
        Carbon::setTestNow($start->copy()->addSecond());
        $plainId = $this->addAndCheck($plain);
        Carbon::setTestNow($start->copy()->addSeconds(2));

        // The first request (the repository, added first) is answered, the second fails.
        [$s] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), ModelStandIn::status(500)]);
        $this->assertSame('queued', $this->describeAndWork());

        $this->assertCount(2, $s->requests(), 'premise: both projects were requested');
        $this->assertSame('A finch tool.', $this->projectRow($repoId)['description'], 'premise: one was described');
        $this->assertNotNull($this->locationRow($plainId)['describe_reason'], 'premise: the other failed');

        $this->assertSame([], $before['repo']->diff(new DirectorySnapshot($repo)), 'nothing written in the repository, .git included');
        $this->assertSame([], $before['plain']->diff(new DirectorySnapshot($plain)), 'nothing written in the plain directory');
    }
}
