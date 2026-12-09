<?php

namespace Tests\Feature\Safety;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\DirectorySnapshot;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * Writing change notes writes nothing in the projects: the
 * `DirectorySnapshot` (every entry, `.git` included) of a dirty repository
 * with a stale index and of a plain directory is identical before and
 * after a scan and a note run in which one note was written and the other
 * request failed.
 */
class NoteNoWriteTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private GitRepoBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_scan_a_note_and_a_failed_note_write_nothing_in_the_projects(): void
    {
        [$s] = $this->chosenStandIn([
            ModelStandIn::ok('A finch tool.'),
            ModelStandIn::ok('A plain project.'),
            ModelStandIn::ok('A note.'),
            ModelStandIn::status(500),
        ]);
        $repo = $this->builder->repo('repo', 'README.md', "The finch tool.\n");
        file_put_contents($repo.'/README.md', "The finch tool, edited.\n");
        $plain = $this->builder->plainDir('plain');
        file_put_contents($plain.'/README.md', "A plain project.\n");

        $start = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($start);
        $repoId = $this->addRepo($this->builder, $repo);
        Carbon::setTestNow($start->copy()->addSecond());
        $plainId = $this->addRepo($this->builder, $plain);
        $this->describedFirst($repoId, $s);
        $this->assertNotNull($this->projectRow($plainId)['description'], 'premise: both are described');

        // A change in each; then a dirty work tree whose index is stale: an
        // un-hardened git status would rewrite the index.
        $this->builder->commit($repo, 'Second', ['b.txt' => "b\n"]);
        file_put_contents($repo.'/README.md', "The finch tool, edited again.\n");
        file_put_contents($plain.'/c.txt', "c\n");
        usleep(1100000);
        $before = ['repo' => new DirectorySnapshot($repo), 'plain' => new DirectorySnapshot($plain)];

        $this->scanAt(null, $repoId, $plainId);
        $this->assertSame('queued', $this->describeAndWork(), 'the changes start a run');
        $this->assertNoFailedJobs();

        $this->assertCount(2, self::noteRequests($s), 'premise: both notes were requested');
        $written = count($this->notesOf($repoId, allowEmpty: true)) + count($this->notesOf($plainId, allowEmpty: true));
        $failed = ($this->locationRow($repoId)['note_reason'] !== null ? 1 : 0) + ($this->locationRow($plainId)['note_reason'] !== null ? 1 : 0);
        $this->assertSame([1, 1], [$written, $failed], 'premise: one note written, one request failed');

        $this->assertSame([], $before['repo']->diff(new DirectorySnapshot($repo)), 'nothing written in the repository, .git included');
        $this->assertSame([], $before['plain']->diff(new DirectorySnapshot($plain)), 'nothing written in the plain directory');
    }
}
