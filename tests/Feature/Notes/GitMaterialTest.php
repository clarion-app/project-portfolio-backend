<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * What a change-note request says about a real repository, read through
 * the real run (scan, describe sweep, queue, stand-in):
 *
 * - rewritten history with a shared commit: the subjects since the common
 *   commit, the rewrite statement, line counts from the starting commit;
 * - a branch switch: both branch names;
 * - a starting commit that no longer exists: the 20 newest subjects, no
 *   line counts, and a statement saying why;
 * - a repository with no commits: no note at its first check, then a note
 *   covering every commit, with line counts from the empty tree;
 * - a detached head moving: the branch shown as "detached";
 * - merge commits with the rest of the range, line counts over all of it;
 * - binary files by name; possibly secret or vendored names left out and
 *   counted; ignored files absent; a link to a file outside listed by name;
 * - a SHA-256 repository;
 * - a commit made while the material is read belongs to the next note,
 *   for an ancestor range and when no common commit exists.
 */
class GitMaterialTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const REWRITE = 'History was rewritten or the branch was switched since the last note';

    private const SECRET_LINE_FORMAT = '%d file names were left out (paths treated as possibly secret or vendored).';

    private const MID_GATHER = 'Committed during the gather';

    private GitRepoBuilder $builder;

    private ModelStandIn $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        [$this->s] = $this->chosenStandIn();
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function rewritten_history_with_a_shared_commit_sends_the_subjects_since_the_common_commit(): void
    {
        $dir = $this->builder->repo('rewritten');
        $shared = $this->builder->head($dir);
        $this->builder->commit($dir, 'Old work', ['old.txt' => "old\n"]);
        $id = $this->added($dir);

        $this->builder->resetHard($dir, $shared);
        $this->builder->commit($dir, 'Rewritten one', ['new1.txt' => "x\ny\n"]);
        $this->builder->commit($dir, 'Rewritten two', ['new2.txt' => "z\n"]);
        $text = $this->noted($id);

        $this->assertSame(['Rewritten two', 'Rewritten one'], $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the subjects since the common commit, newest first');
        $this->assertStringNotContainsString('Old work', $text, 'the rewritten-away subject is not sent');
        $this->assertStringContainsString(self::REWRITE, (string) self::noteSection($text, 'BRANCH'));
        $diff = $this->sectionLines($text, 'DIFF STATISTICS');
        $this->assertContains('+0 -1 old.txt', $diff, 'line counts from the starting commit');
        $this->assertContains('+2 -0 new1.txt', $diff);
        $this->assertContains('+1 -0 new2.txt', $diff);
        $this->assertSame('history_rewritten', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function a_branch_switch_names_both_branches(): void
    {
        $dir = $this->builder->repo('switch');
        $id = $this->added($dir);

        $this->builder->branch($dir, 'feature/spectrogram');
        $this->builder->checkout($dir, 'feature/spectrogram');
        $this->builder->commit($dir, 'Feature work', ['f.txt' => "f\n"]);
        $text = $this->noted($id);

        $branch = (string) self::noteSection($text, 'BRANCH');
        $this->assertStringContainsString('feature/spectrogram', $branch, 'the current branch');
        $this->assertStringContainsString('main', $branch, 'the previous branch');
        $this->assertSame(['Feature work'], $this->sectionLines($text, 'COMMIT SUBJECTS'));
        $this->assertSame('branch_switched', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function a_starting_commit_that_no_longer_exists_sends_the_20_newest_subjects_and_no_line_counts(): void
    {
        $dir = $this->builder->repo('forgotten');
        $root = $this->builder->head($dir);
        $gone = $this->builder->commit($dir, 'Gone for good', ['gone.txt' => "g\n"]);
        $id = $this->added($dir);

        $this->builder->resetHard($dir, $root);
        for ($i = 1; $i <= 25; $i++) {
            $this->builder->commit($dir, "Rewrite {$i}", ["r{$i}.txt" => "{$i}\n"]);
        }
        $this->builder->forgetCommit($dir, $gone);
        $text = $this->noted($id);

        $expected = [];
        for ($i = 25; $i >= 6; $i--) {
            $expected[] = "Rewrite {$i}";
        }
        $subjects = self::noteSection($text, 'COMMIT SUBJECTS');
        $this->assertNotNull($subjects, 'the request has a COMMIT SUBJECTS section');
        $this->assertSame($expected, array_slice(explode("\n", $subjects), 0, 20), 'the 20 newest subjects, newest first');
        $this->assertStringNotContainsString('Rewrite 5', $text, 'no older subject');
        $this->assertStringNotContainsString('Gone for good', $text);
        $this->assertNull(self::noteSection($text, 'DIFF STATISTICS'), 'no line counts');
        $this->assertStringContainsString('previous commit no longer exists', $text, 'the request says why');
        $this->assertSame('history_rewritten', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function a_repository_with_no_commits_gets_its_first_note_at_its_first_commit(): void
    {
        $dir = $this->builder->noCommits('fresh');
        file_put_contents($dir.'/README.md', "A fresh project.\n");
        file_put_contents($dir.'/draft.txt', "one\ntwo\n");
        $id = $this->added($dir);
        $this->assertNoteColumns($id, ['note_base_kind' => 'git', 'note_base_head_oid' => null, 'note_owed_since' => null], context: 'premise, no commits: ');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true), 'no note at the first check');

        $this->builder->commit($dir, 'First commit');
        $text = $this->noted($id);

        $subjects = $this->sectionLines($text, 'COMMIT SUBJECTS');
        $this->assertContains('First commit', $subjects);
        $this->assertContains('The note covers every commit made so far.', $subjects);
        $diff = $this->sectionLines($text, 'DIFF STATISTICS');
        $this->assertContains('+1 -0 README.md', $diff, 'line counts from the empty tree');
        $this->assertContains('+2 -0 draft.txt', $diff);
        $this->assertSame('commits', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function a_detached_head_moving_is_noted_with_the_branch_shown_as_detached(): void
    {
        $dir = $this->builder->repo('detached');
        $older = $this->builder->head($dir);
        $newer = $this->builder->commit($dir, 'Second', ['b.txt' => "b\n"]);
        $this->builder->detach($dir, $older);
        $id = $this->added($dir);

        $this->builder->detach($dir, $newer);
        $text = $this->noted($id);

        $this->assertStringContainsString('detached', (string) self::noteSection($text, 'BRANCH'));
        $this->assertSame(['Second'], $this->sectionLines($text, 'COMMIT SUBJECTS'));
        $this->assertSame('commits', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function merge_commits_are_included_and_the_line_counts_cover_the_whole_range(): void
    {
        $dir = $this->builder->repo('merges');
        $id = $this->added($dir);

        $this->builder->branch($dir, 'topic');
        $this->builder->checkout($dir, 'topic');
        $this->builder->commit($dir, 'Topic one', ['t.txt' => "t\n"]);
        $this->builder->checkout($dir, 'main');
        $this->builder->commit($dir, 'Main one', ['m.txt' => "m\n"]);
        $this->builder->merge($dir, 'topic', 'Merge the topic');
        $text = $this->noted($id);

        $subjects = $this->sectionLines($text, 'COMMIT SUBJECTS');
        foreach (['Merge the topic', 'Main one', 'Topic one'] as $subject) {
            $this->assertContains($subject, $subjects);
        }
        $diff = $this->sectionLines($text, 'DIFF STATISTICS');
        $this->assertContains('+1 -0 t.txt', $diff, 'the merged branch is in the line counts');
        $this->assertContains('+1 -0 m.txt', $diff);
        $this->assertSame('commits', $this->notesOf($id)[0]['change_kind']);
    }

    #[Test]
    public function binary_ignored_and_linked_files_are_named_as_the_rules_say_and_never_read(): void
    {
        $dir = $this->builder->repo('files');
        $id = $this->added($dir);

        $this->builder->binaryFile($dir, 'logo.png');
        $this->builder->commit($dir, 'Add the logo', ['src/app.php' => "<?php\n"]);
        $ignored = $this->builder->ignoredFile($dir);
        [$link, $target] = $this->builder->symlinkOutside($dir);
        $targetContent = trim((string) file_get_contents($target));
        $text = $this->noted($id);

        $diff = $this->sectionLines($text, 'DIFF STATISTICS');
        $this->assertContains('binary logo.png', $diff, 'a binary file by name, with no line counts');
        $this->assertSame([], array_values(array_filter($diff, static fn (string $line): bool => str_starts_with($line, '+') && str_ends_with($line, 'logo.png'))));
        $this->assertContains('+1 -0 src/app.php', $diff);
        $this->assertStringNotContainsString($ignored, $text, 'an ignored file is absent');
        $this->assertContains('new '.$link, $this->sectionLines($text, 'UNCOMMITTED FILES'), 'the link by its name');
        $this->assertStringNotContainsString($target, $text, "the link's target is not sent");
        $this->assertStringNotContainsString($targetContent, $text, "the target's content is never read");
    }

    #[Test]
    public function possibly_secret_and_vendored_names_are_left_out_and_counted(): void
    {
        $dir = $this->builder->repo('secrets');
        $id = $this->added($dir);

        $this->builder->writeSecrets($dir);
        $this->builder->commit($dir, 'Add the configuration', [
            'vendor/acme/lib.php' => "<?php\n",
            'src/app.php'         => "<?php\n",
        ]);
        // Uncommitted: the three committed secrets changed, a new key file,
        // a new vendored file, and one ordinary file.
        $this->builder->writeSecrets($dir);
        file_put_contents($dir.'/deploy.pem', "SECRET-DEPLOY\n");
        file_put_contents($dir.'/vendor/acme/new.php', "<?php\n");
        file_put_contents($dir.'/notes.txt', "n\n");
        $text = $this->noted($id);

        $diff = $this->sectionLines($text, 'DIFF STATISTICS');
        $this->assertContains('+1 -0 src/app.php', $diff);
        $this->assertContains(sprintf(self::SECRET_LINE_FORMAT, 4), $diff, 'three secrets and one vendored file committed');
        $uncommitted = $this->sectionLines($text, 'UNCOMMITTED FILES');
        $this->assertContains('new notes.txt', $uncommitted);
        $this->assertContains(sprintf(self::SECRET_LINE_FORMAT, 5), $uncommitted, 'three changed secrets, a new key and a new vendored file');
        foreach (['.env', 'id_rsa', 'server.pem', 'deploy.pem', 'vendor/', 'SECRET-'] as $withheld) {
            $this->assertStringNotContainsString($withheld, $text, "no {$withheld} in the request");
        }
    }

    #[Test]
    public function a_sha256_repository_produces_a_note(): void
    {
        $dir = $this->builder->sha256('sha-repo');
        $id = $this->added($dir);

        $head = $this->builder->commit($dir, 'SHA work', ['sha.txt' => "s\n"]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $head, 'premise: a SHA-256 repository');
        $text = $this->noted($id);

        $this->assertSame(['SHA work'], $this->sectionLines($text, 'COMMIT SUBJECTS'));
        $this->assertContains('+1 -0 sha.txt', $this->sectionLines($text, 'DIFF STATISTICS'));
        $this->assertNoteColumns($id, ['note_base_head_oid' => $head], context: 'after the note: ');
    }

    #[Test]
    public function a_commit_made_while_the_material_is_read_belongs_to_the_next_note(): void
    {
        $dir = $this->builder->repo('mid-gather');
        $id = $this->added($dir);

        $gathered = $this->builder->commit($dir, 'Before the gather', ['a.txt' => "a\n"]);
        $this->assertMidGatherCommitWaitsForTheNextNote($id, $dir, $gathered, ['Before the gather']);
    }

    #[Test]
    public function a_commit_made_while_the_material_is_read_after_a_rewrite_with_no_common_commit_belongs_to_the_next_note(): void
    {
        $dir = $this->builder->repo('mid-gather-rewritten');
        $id = $this->added($dir);

        $this->builder->amend($dir, 'Rewritten root');
        $gathered = $this->builder->commit($dir, 'After the rewrite', ['a.txt' => "a\n"]);
        $text = $this->assertMidGatherCommitWaitsForTheNextNote($id, $dir, $gathered, ['After the rewrite', 'Rewritten root']);
        $this->assertStringContainsString(self::REWRITE, (string) self::noteSection($text, 'BRANCH'), 'premise: no common commit, a rewrite');
    }

    // ------------------------------------------------------------------

    /** Add $dir (its first check sets the starting point) and describe it first. Returns the project id. */
    private function added(string $dir): string
    {
        $id = $this->addRepo($this->builder, $dir);
        $this->describedFirst($id, $this->s);

        return $id;
    }

    /** The next scan, describe sweep and queue make exactly one note request; returns its text. */
    private function noted(string $id, int $before = 0): string
    {
        $this->assertSame('queued', $this->scanAndNote($id), 'the change starts a run');

        return $this->oneNoteRequest($this->s, $before);
    }

    /**
     * The scan has not yet seen the head $gathered: it sees it, then the
     * describe sweep runs with git-commit-on-log, which commits on top of
     * the branch at the job's first `log`. That note's subjects are
     * $subjects only; the starting point is $gathered; the new commit is
     * owed at the next check and is the only subject of the next note, an
     * hour later. Returns the first note request's text.
     *
     * @param list<string> $subjects
     */
    private function assertMidGatherCommitWaitsForTheNextNote(string $id, string $dir, string $gathered, array $subjects): string
    {
        $this->scanAt(null, $id);
        $this->builder->commitOnLog($dir, self::MID_GATHER);
        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();
        $this->assertNotSame($gathered, $this->builder->head($dir), 'premise: a commit was made during the gather');

        $text = $this->oneNoteRequest($this->s);
        $this->assertSame($subjects, $this->sectionLines($text, 'COMMIT SUBJECTS'), 'the subjects up to the gathered head only');
        $this->assertStringNotContainsString(self::MID_GATHER, $text, 'the commit made during the gather is not in this note');
        $this->assertNoteColumns($id, ['note_base_head_oid' => $gathered], context: 'the starting point is the gathered head: ');
        $noted = Carbon::now('UTC');

        $this->scanAt(null, $id);
        $this->assertNotNull($this->locationRow($id)['note_owed_since'], 'the commit made during the gather is owed');
        $this->scanAt($noted->copy()->addMinutes(61)->startOfSecond(), $id);
        $this->assertSame('queued', $this->describeAndWork(), 'the next note starts a run');
        $this->assertSame([self::MID_GATHER], $this->sectionLines($this->oneNoteRequest($this->s, 1, 'next note: '), 'COMMIT SUBJECTS'), 'the next note has it');

        return $text;
    }
}
