<?php

namespace Tests\Feature\Safety;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * A change note of a hostile repository (its configuration names the
 * marker program as textconv, clean and smudge filter, fsmonitor, pager,
 * external diff and hook) reads the subjects and line counts and asks the
 * model, and the marker program never runs. No remote is contacted: the
 * logging wrapper sees no remote or fetch call.
 */
class NoteHostileRepositoryTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private GitRepoBuilder $builder;

    /** @var list<string> */
    private array $logsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->logsBefore = glob('/tmp/pp-git-logging-*.log') ?: [];
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        foreach (array_diff(glob('/tmp/pp-git-logging-*.log') ?: [], $this->logsBefore) as $log) {
            @unlink($log);
        }
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_note_of_a_hostile_repository_never_starts_what_it_names_and_contacts_no_remote(): void
    {
        [$s] = $this->chosenStandIn();
        $dir = $this->builder->repo('hostile', 'README.md', "The finch tool.\n");
        $this->builder->hostile($dir);
        config(['project-portfolio.git_binary' => $this->builder->bin('git-logging')]);
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $s);

        $this->builder->commit($dir, 'Hostile change', ['src/app.php' => "<?php\n// one\n// two\n"]);
        file_put_contents($dir.'/README.md', "The finch tool, edited.\n");
        @unlink($this->builder->markerLog($dir));
        $this->assertSame('queued', $this->scanAndNote($id), 'the change starts a run');

        $text = $this->oneNoteRequest($s);
        $this->assertSame(['Hostile change'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'premise: the subjects were read');
        $this->assertContains('+3 -0 src/app.php', $this->sectionLines($text, 'DIFF STATISTICS'), 'premise: the line counts were read');
        $this->assertContains('modified README.md', $this->sectionLines($text, 'UNCOMMITTED FILES'), 'premise: the work tree was read');
        $this->assertCount(1, $this->notesOf($id), 'premise: the note was written');
        $this->assertFalse($this->builder->markerRan($dir), 'the program the repository names never runs');

        $log = '/tmp/pp-git-logging-'.substr(hash('sha256', $dir), 0, 20).'.log';
        $this->assertFileExists($log, 'premise: the logging wrapper logged the calls');
        foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'args: ')) {
                $this->assertDoesNotMatchRegularExpression('/\b(fetch|remote|ls-remote|pull|push|clone)\b/', $line, 'no remote is contacted');
            }
        }
    }
}
