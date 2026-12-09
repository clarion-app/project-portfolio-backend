<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * What the scan counts as a change for notes, on real repositories and
 * directories, driven through the add over HTTP, the queued first check
 * and `project-portfolio:scan`.
 *
 * After the first check, a commit, a branch switch, a detached head
 * moving, a new uncommitted file, a file reverted to clean, a reset to an
 * older commit, and a plain directory's added, modified, removed or
 * touched file each make what the scan saw differ from the starting point,
 * and a note is owed from the first check that saw it, kept on later
 * checks. Going back to the starting state clears it. A further edit to an
 * already uncommitted file, a possibly secret or vendored name on its own,
 * a file added inside an already untracked folder, and a commit reset
 * back to the starting point with the same uncommitted set are not
 * changes. A check held back for coalescing records what it saw as a saved
 * one does; error and missing outcomes leave every note column alone. The
 * scan starts no extra git process, writes no listing for a repository,
 * queues nothing and asks no model.
 */
class ChangeRuleTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    /**
     * The git processes one later check of the fixture in
     * the_scan_adds_no_git_process_queues_nothing_and_asks_no_model() started
     * before change notes: measured with the logging wrapper on the
     * package's main branch (f3e7808), the same fixture and steps.
     */
    private const GIT_PROCESSES_PER_CHECK = 8;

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
    public function a_commit_is_owed_from_the_first_check_that_saw_it_and_stays_owed(): void
    {
        $dir = $this->builder->repo('commit');
        $base = $this->builder->head($dir);
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($base, 'main');
        $this->assertGitStartingPoint($id, $basePrint, $base, 'main', false, 0, Carbon::now('UTC'), context: 'first check: ');

        $next = $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $first = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($next, 'main'), $basePrint, $first, 'a commit');

        $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($next, 'main'), $basePrint, $first, 'a later check keeps when it was first seen: ');

        $this->builder->resetHard($dir, $base);
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'back at the starting commit');
    }

    #[Test]
    public function a_branch_switch_a_reset_to_an_older_commit_and_a_detached_head_are_changes(): void
    {
        $dir = $this->builder->repo('branches');
        $older = $this->builder->head($dir);
        $base = $this->builder->commit($dir, 'Second', ['b.txt' => "b\n"]);
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($base, 'main');
        $this->assertGitStartingPoint($id, $basePrint, $base, 'main', false, 0, Carbon::now('UTC'), context: 'first check: ');

        $this->builder->branch($dir, 'feature');
        $this->builder->checkout($dir, 'feature');
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($base, 'feature'), $basePrint, $at, 'a branch switch at the same commit');
        $this->builder->checkout($dir, 'main');
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'switched back');

        $this->builder->resetHard($dir, $older);
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($older, 'main'), $basePrint, $at, 'reset --hard to an older commit');
        $this->builder->resetHard($dir, $base);
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'reset back');

        $this->builder->detach($dir, $base);
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($base, null), $basePrint, $at, 'a detached head at the same commit');
    }

    #[Test]
    public function a_detached_head_moving_is_a_change(): void
    {
        $dir = $this->builder->repo('detached');
        $older = $this->builder->head($dir);
        $newer = $this->builder->commit($dir, 'Second', ['b.txt' => "b\n"]);
        $this->builder->detach($dir, $older);
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($older, null);
        $this->assertGitStartingPoint($id, $basePrint, $older, null, true, 0, Carbon::now('UTC'), context: 'first check: ');

        $this->builder->detach($dir, $newer);
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($newer, null), $basePrint, $at, 'the detached head moved');

        $this->builder->detach($dir, $older);
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'the detached head moved back');
    }

    #[Test]
    public function a_new_uncommitted_file_and_a_file_reverted_to_clean_are_changes(): void
    {
        $dir = $this->builder->repo('uncommitted', 'README.md', "hello\n");
        $head = $this->builder->head($dir);
        file_put_contents($dir.'/README.md', "hello, edited\n");
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($head, 'main', ['README.md' => 'modified']);
        $this->assertGitStartingPoint($id, $basePrint, $head, 'main', false, 1, Carbon::now('UTC'), context: 'first check: ');

        file_put_contents($dir.'/todo.txt', "new\n");
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($head, 'main', ['README.md' => 'modified', 'todo.txt' => 'new']), $basePrint, $at, 'a new uncommitted file');
        unlink($dir.'/todo.txt');
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'the new file removed again');

        file_put_contents($dir.'/README.md', "hello\n");
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($head, 'main'), $basePrint, $at, 'a file reverted to clean');
        file_put_contents($dir.'/README.md', "hello, edited differently and at greater length\n");
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'uncommitted again (its size is not part of it)');

        unlink($dir.'/README.md');
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($head, 'main', ['README.md' => 'deleted']), $basePrint, $at, 'a tracked file deleted');
    }

    #[Test]
    public function further_edits_secret_and_vendored_names_and_files_inside_an_untracked_folder_are_not_changes(): void
    {
        $dir = $this->builder->repo('quiet', 'README.md', "hello\n");
        $head = $this->builder->head($dir);
        file_put_contents($dir.'/README.md', "hello, edited\n");
        mkdir($dir.'/notes');
        file_put_contents($dir.'/notes/a.txt', "a\n");
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($head, 'main', ['README.md' => 'modified', 'notes/' => 'new']);
        $this->assertGitStartingPoint($id, $basePrint, $head, 'main', false, 2, Carbon::now('UTC'), context: 'first check: ');

        file_put_contents($dir.'/README.md', "hello, edited again, now much longer than before\n");
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'a further edit to an already uncommitted file');

        file_put_contents($dir.'/.env', "APP_KEY=x\n");
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'a .env becoming uncommitted on its own');

        $this->builder->writeSecrets($dir);
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'id_rsa and *.pem names becoming uncommitted on their own');

        mkdir($dir.'/vendor/acme', 0700, true);
        file_put_contents($dir.'/vendor/acme/lib.php', "<?php\n");
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'a file under vendor/ becoming uncommitted on its own');

        file_put_contents($dir.'/notes/b.txt', "b\n");
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'a file added inside an already untracked folder');
    }

    #[Test]
    public function a_commit_reset_back_to_the_starting_point_with_the_same_uncommitted_set_is_not_owed(): void
    {
        $dir = $this->builder->repo('reset-back', 'README.md', "hello\n");
        $base = $this->builder->head($dir);
        file_put_contents($dir.'/README.md', "hello, edited\n");
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($base, 'main', ['README.md' => 'modified']);
        $this->assertGitStartingPoint($id, $basePrint, $base, 'main', false, 1, Carbon::now('UTC'), context: 'first check: ');

        $next = $this->builder->commit($dir, 'Commit the edit', ['extra.txt' => "x\n"]);
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($next, 'main'), $basePrint, $at, 'the commit');

        $this->builder->resetHard($dir, $base);
        file_put_contents($dir.'/README.md', "hello, edited\n");
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'reset back to the starting commit with the same uncommitted set');
    }

    #[Test]
    public function a_plain_directory_file_added_modified_removed_or_touched_is_a_change(): void
    {
        $dir = $this->builder->plainDir('plain');
        file_put_contents($dir.'/a.txt', "alpha\n");
        file_put_contents($dir.'/b.txt', "beta\n");
        touch($dir.'/a.txt', 1767225600);
        touch($dir.'/b.txt', 1767225600);
        $id = $this->addRepo($this->builder, $dir);
        $baseFiles = self::plainFiles($dir, ['a.txt', 'b.txt']);
        $basePrint = NoteFingerprint::plain($baseFiles);
        $this->assertPlainStartingPoint($id, $baseFiles, Carbon::now('UTC'), context: 'first check: ');

        file_put_contents($dir.'/c.txt', "gamma\n");
        $at = $this->scanned($id);
        $this->assertOwed($id, NoteFingerprint::plain(self::plainFiles($dir, ['a.txt', 'b.txt', 'c.txt'])), $basePrint, $at, 'a file added');
        $this->scanned($id);
        $this->assertOwed($id, NoteFingerprint::plain(self::plainFiles($dir, ['a.txt', 'b.txt', 'c.txt'])), $basePrint, $at, 'a later check keeps when it was first seen: ');
        unlink($dir.'/c.txt');
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'the added file removed again');

        file_put_contents($dir.'/a.txt', "alpha, longer\n");
        touch($dir.'/a.txt', 1767225600);
        $at = $this->scanned($id);
        $this->assertOwed($id, NoteFingerprint::plain(self::plainFiles($dir, ['a.txt', 'b.txt'])), $basePrint, $at, 'a file modified');
        file_put_contents($dir.'/a.txt', "alpha\n");
        touch($dir.'/a.txt', 1767225600);
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'the modification undone');

        unlink($dir.'/b.txt');
        $at = $this->scanned($id);
        $this->assertOwed($id, NoteFingerprint::plain(self::plainFiles($dir, ['a.txt'])), $basePrint, $at, 'a file removed');
        file_put_contents($dir.'/b.txt', "beta\n");
        touch($dir.'/b.txt', 1767225600);
        $this->scanned($id);
        $this->assertNotOwed($id, $basePrint, 'the removed file back as it was');

        touch($dir.'/a.txt', 1767225600 + 86400);
        $at = $this->scanned($id);
        $this->assertOwed($id, NoteFingerprint::plain(self::plainFiles($dir, ['a.txt', 'b.txt'])), $basePrint, $at, 'a file touched');
    }

    #[Test]
    public function a_check_held_back_by_coalescing_records_what_it_saw_as_a_saved_check_does(): void
    {
        $dir = $this->builder->repo('held');
        $head = $this->builder->head($dir);
        $id = $this->addRepo($this->builder, $dir);
        $basePrint = self::gitNotePrint($head, 'main');

        // Uncommitted work opens the coalescing hour (saved).
        file_put_contents($dir.'/first.txt', "one\n");
        $first = $this->scanned($id);
        $opened = $this->locationRow($id);
        $this->assertNotNull($opened['coalesced_publish_at'], 'premise: the hour is open');
        $this->assertOwed($id, self::gitNotePrint($head, 'main', ['first.txt' => 'new']), $basePrint, $first, 'the saved check');

        // More inside the hour: held, but what was seen is recorded.
        file_put_contents($dir.'/second.txt', "two\n");
        $this->scanned($id);
        $this->assertSame($opened['fingerprint'], $this->locationRow($id)['fingerprint'], 'premise: the check was held');
        $this->assertOwed($id, self::gitNotePrint($head, 'main', ['first.txt' => 'new', 'second.txt' => 'new']), $basePrint, $first, 'the held check');

        // Back to the starting state inside the hour: held, nothing owed.
        unlink($dir.'/first.txt');
        unlink($dir.'/second.txt');
        $this->scanned($id);
        $this->assertSame($opened['fingerprint'], $this->locationRow($id)['fingerprint'], 'premise: the check was held');
        $this->assertNotOwed($id, $basePrint, 'the held check back at the starting state');

        // A plain directory's change inside the hour is held the same way.
        $plain = $this->builder->plainDir('held-plain');
        file_put_contents($plain.'/a.txt', "a\n");
        $plainId = $this->addRepo($this->builder, $plain);
        $plainBase = NoteFingerprint::plain(self::plainFiles($plain, ['a.txt']));
        file_put_contents($plain.'/b.txt', "b\n");
        $plainFirst = $this->scanned($plainId);
        $plainOpened = $this->locationRow($plainId);
        $this->assertNotNull($plainOpened['coalesced_publish_at'], 'premise: the plain hour is open');
        file_put_contents($plain.'/c.txt', "c\n");
        $this->scanned($plainId);
        $this->assertSame($plainOpened['fingerprint'], $this->locationRow($plainId)['fingerprint'], 'premise: the plain check was held');
        $this->assertOwed($plainId, NoteFingerprint::plain(self::plainFiles($plain, ['a.txt', 'b.txt', 'c.txt'])), $plainBase, $plainFirst, 'the held plain check');
    }

    #[Test]
    public function error_and_missing_outcomes_leave_every_note_column_unchanged(): void
    {
        $dir = $this->builder->repo('errors');
        $base = $this->builder->head($dir);
        $id = $this->addRepo($this->builder, $dir);
        $next = $this->builder->commit($dir, 'Second', ['b.txt' => "b\n"]);
        $at = $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($next, 'main'), self::gitNotePrint($base, 'main'), $at, 'premise');
        $before = $this->noteColumns($id);

        // An error: the project's directory now lies outside the allowed roots.
        $this->builder->commit($dir, 'Third', ['c.txt' => "c\n"]);
        $this->allowRoots($this->builder->plainDir('narrow'));
        $this->scanned($id);
        $this->assertSame('outside_allowed', $this->locationRow($id)['error_code'], 'premise: the check failed');
        $this->assertSame($before, $this->noteColumns($id), 'an error outcome leaves every note column');

        // Missing: the directory renamed away.
        $this->allowRoots($this->builder->root());
        rename($dir, $dir.'-away');
        $this->scanned($id);
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'premise: the project is missing');
        $this->assertSame($before, $this->noteColumns($id), 'a missing outcome leaves every note column');

        // Back: the next successful check records what it sees.
        rename($dir.'-away', $dir);
        $this->scanned($id);
        $this->assertOwed($id, self::gitNotePrint($this->builder->head($dir), 'main'), self::gitNotePrint($base, 'main'), $at, 'back after the error and the absence: ');
    }

    #[Test]
    public function the_scan_adds_no_git_process_queues_nothing_and_asks_no_model(): void
    {
        [$standIn] = $this->chosenStandIn();
        config(['project-portfolio.git_binary' => $this->builder->bin('git-logging')]);
        $dir = $this->builder->repo('quiet-scan');
        file_put_contents($dir.'/todo.txt', "later\n");
        $base = $this->builder->head($dir);
        $id = $this->addRepo($this->builder, $dir);

        $next = $this->builder->commit($dir, 'Second, with the uncommitted file', ['b.txt' => "b\n"]);
        $log = $this->gitLogFor($dir);
        @unlink($log);
        $at = $this->scanned($id);

        $this->assertSame(self::GIT_PROCESSES_PER_CHECK, $this->gitProcesses($log), 'the check starts exactly the git processes it started before notes');
        $this->assertSame(0, DB::table('jobs')->count(), 'the scan queues nothing');
        $this->assertSame([], $standIn->requests(), 'no model is asked');
        $this->assertNull($this->noteListing($id, allowEmpty: true), 'no listing is stored for a git repository');
        $this->assertOwed($id, self::gitNotePrint($next, 'main'), self::gitNotePrint($base, 'main', ['todo.txt' => 'new']), $at, 'the commit is seen');
    }

    // ------------------------------------------------------------------

    /** Move the clock past the scan interval and run one sweep, which must check $projectId. Returns the check time. */
    private function scanned(string $projectId): Carbon
    {
        $at = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        $this->scanAt($at, $projectId);

        return $at;
    }

    /** What was seen is $seen, differs from the unchanged starting point $base, and is owed since $since. */
    private function assertOwed(string $projectId, string $seen, string $base, Carbon $since, string $what): void
    {
        $this->assertNotSame($base, $seen, "premise ({$what}): the expected state differs from the starting point");
        $this->assertNoteColumns($projectId, [
            'note_base_fingerprint' => $base,
            'note_seen_fingerprint' => $seen,
            'note_owed_since'       => $since,
        ], context: "{$what}: ");
    }

    /** What was seen equals the unchanged starting point $base; nothing is owed. */
    private function assertNotOwed(string $projectId, string $base, string $what): void
    {
        $this->assertNoteColumns($projectId, [
            'note_base_fingerprint' => $base,
            'note_seen_fingerprint' => $base,
            'note_owed_since'       => null,
        ], context: "{$what}: ");
    }

    /** The logging wrapper's log for git started in $dir (the wrapper derives it from the working directory). */
    private function gitLogFor(string $dir): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $dir), 0, 20).'.log';
    }

    /** The git processes the wrapper logged in $log. */
    private function gitProcesses(string $log): int
    {
        $this->assertFileExists($log, 'the logging wrapper logged the check');

        return count(array_filter(
            file($log, FILE_IGNORE_NEW_LINES) ?: [],
            static fn (string $line): bool => str_starts_with($line, 'args: '),
        ));
    }
}
