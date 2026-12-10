<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * Projects that existed before change notes: their rows are built through
 * the real earlier paths (added over HTTP, checked by the queued check and
 * the scan, described by the stand-in model), then the note columns are
 * left exactly as the change-notes migration leaves them (all null, no
 * listing). The next `project-portfolio:scan` sets each starting point
 * from the current state, silently: nothing is owed, nothing is asked,
 * no note is written, nothing more is published, and the descriptions
 * and every scan column stay as they were. A check the scan holds back
 * for coalescing sets the starting point the same way.
 *
 * Three simulated hours of scans and describe runs every minute after the
 * upgrade ask for nothing and write no note; the descriptions stay. The
 * first commit after that gets exactly one note.
 */
class UpgradeTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const ANSWER_GIT = 'A long-lived tool for cataloguing field recordings.';

    private const ANSWER_PLAIN = 'A folder of exported survey data.';

    private GitRepoBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->builder->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function the_next_scan_sets_each_starting_point_from_the_current_state_and_nothing_else(): void
    {
        // A repository with years of history and uncommitted work.
        $git = $this->builder->noCommits('legacy-tool');
        $this->builder->commitAt($git, '2023-03-01T10:00:00Z', 'Start the catalogue', [
            'README.md' => "# Legacy tool\nCatalogues field recordings.\n",
            'src/a.php' => "<?php // a\n",
        ]);
        $this->builder->commitAt($git, '2024-06-15T12:30:00Z', 'Add the exporter', ['src/export.php' => "<?php // export\n"]);
        $head = $this->builder->commitAt($git, '2025-11-20T08:15:00Z', 'Tidy the exporter', ['src/export.php' => "<?php // export, tidied\n"]);
        file_put_contents($git.'/src/a.php', "<?php // a, edited and not committed\n");
        mkdir($git.'/notes');
        file_put_contents($git.'/notes/todo.txt', "later\n");
        file_put_contents($git.'/.env', "APP_KEY=legacy\n");

        // A plain directory.
        $plain = $this->builder->plainDir('legacy-plain');
        file_put_contents($plain.'/README.md', "Survey exports.\n");
        mkdir($plain.'/data');
        file_put_contents($plain.'/data/a.csv', "x,y\n1,2\n");
        $this->writtenBeforeTheClock($git.'/src/a.php', $git.'/notes/todo.txt', $git.'/.env', $plain.'/README.md', $plain.'/data/a.csv');

        $owner = $this->makeUser();
        $gitId = $this->addRepo($this->builder, $git, $owner);
        $plainId = $this->addRepo($this->builder, $plain, $owner);

        [$standIn] = $this->chosenStandIn([ModelStandIn::ok(self::ANSWER_GIT), ModelStandIn::ok(self::ANSWER_PLAIN)]);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the description run starts');
        $this->assertNoFailedJobs();
        $this->assertNotNull($this->projectRow($gitId)['description'], 'premise: the repository is described');
        $this->assertNotNull($this->projectRow($plainId)['description'], 'premise: the directory is described');
        $requestsBefore = count($standIn->requests());
        $this->assertSame(2, $requestsBefore, 'premise: two description requests');

        $this->asBeforeTheUpgrade();

        $projectsBefore = [$gitId => $this->projectRow($gitId), $plainId => $this->projectRow($plainId)];
        $scanBefore = [$gitId => $this->scanColumns($gitId), $plainId => $this->scanColumns($plainId)];
        $bridge = $this->enableRecordingBridge();

        $at = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        $this->scanAt($at, $gitId, $plainId);

        $this->assertGitStartingPoint(
            $gitId,
            self::gitNotePrint($head, 'main', ['src/a.php' => 'modified', 'notes/' => 'new']),
            $head,
            'main',
            false,
            2,
            $at,
            context: 'git: ',
        );
        $this->assertNoteColumns($gitId, ['note_hour_from' => null, 'note_attempt_id' => null, 'note_attempted_at' => null, 'note_failed_at' => null, 'note_reason' => null]);
        $this->assertNull($this->noteListing($gitId, allowEmpty: true), 'no listing is stored for a git repository');

        $this->assertPlainStartingPoint($plainId, self::plainFiles($plain, ['README.md', 'data/a.csv']), $at, context: 'plain: ');
        $this->assertNoteColumns($plainId, ['note_hour_from' => null, 'note_attempt_id' => null, 'note_attempted_at' => null, 'note_failed_at' => null, 'note_reason' => null]);

        foreach ([$gitId, $plainId] as $id) {
            $this->assertSame($projectsBefore[$id], $this->projectRow($id), 'the project record (and its description) is unchanged');
            $this->assertSame($scanBefore[$id], $this->scanColumns($id), 'the scan columns are unchanged');
        }
        $this->assertSame([], $bridge->published, 'nothing is published by the upgrade check');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no change note');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued');
        $this->assertCount($requestsBefore, $standIn->requests(), 'no model request');
    }

    #[Test]
    public function a_check_held_back_by_coalescing_also_sets_the_starting_point_silently(): void
    {
        $dir = $this->builder->repo('held');
        $head = $this->builder->head($dir);
        $id = $this->addRepo($this->builder, $dir);

        // Uncommitted work opens the coalescing hour (saved).
        file_put_contents($dir.'/first.txt', "one\n");
        $this->writtenBeforeTheClock($dir.'/first.txt');
        $this->scanAt(null, $id);
        $opened = $this->locationRow($id);
        $this->assertNotNull($opened['coalesced_publish_at'], 'premise: the hour is open');

        $this->asBeforeTheUpgrade();

        // More uncommitted work inside the hour: held.
        file_put_contents($dir.'/second.txt', "two\n");
        $this->writtenBeforeTheClock($dir.'/second.txt');
        $at = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        $this->scanAt($at, $id);
        $this->assertSame($opened['fingerprint'], $this->locationRow($id)['fingerprint'], 'premise: the check was held');

        $this->assertGitStartingPoint(
            $id,
            self::gitNotePrint($head, 'main', ['first.txt' => 'new', 'second.txt' => 'new']),
            $head,
            'main',
            false,
            2,
            $at,
        );
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no change note');
    }

    #[Test]
    public function three_hours_after_the_upgrade_bring_no_burst_and_the_next_commit_one_note(): void
    {
        $git = $this->builder->noCommits('legacy-tool');
        $this->builder->commitAt($git, '2023-03-01T10:00:00Z', 'Start the catalogue', ['README.md' => "# Legacy tool\n", 'src/a.php' => "<?php // a\n"]);
        $this->builder->commitAt($git, '2025-11-20T08:15:00Z', 'Add the exporter', ['src/export.php' => "<?php // export\n"]);
        file_put_contents($git.'/src/a.php', "<?php // a, edited and not committed\n");
        file_put_contents($git.'/todo.txt', "later\n");
        $plain = $this->builder->plainDir('legacy-plain');
        file_put_contents($plain.'/README.md', "Survey exports.\n");
        $this->writtenBeforeTheClock($git.'/src/a.php', $git.'/todo.txt', $plain.'/README.md');

        $owner = $this->makeUser();
        $gitId = $this->addRepo($this->builder, $git, $owner);
        $plainId = $this->addRepo($this->builder, $plain, $owner);
        [$standIn] = $this->chosenStandIn([ModelStandIn::ok(self::ANSWER_GIT), ModelStandIn::ok(self::ANSWER_PLAIN), ModelStandIn::ok('The exporter gained a CSV option.')]);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute());
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the description run starts');
        $this->assertCount(2, $standIn->requests(), 'premise: two description requests');

        $this->asBeforeTheUpgrade();
        $described = [$gitId => $this->descriptionOf($gitId), $plainId => $this->descriptionOf($plainId)];

        $outcomes = $this->everyMinuteFor(180);

        $this->assertNotNull($this->locationRow($gitId)['note_base_fingerprint'], 'premise: the scans set the starting points');
        $this->assertSame([], array_values(array_diff($outcomes, ['nothing'])), 'no run starts');
        $this->assertCount(2, $standIn->requests(), 'no request at all');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no change note');
        foreach ($described as $id => $description) {
            $this->assertSame($description, $this->descriptionOf($id), 'the description is unchanged');
        }

        $this->builder->commit($git, 'Add a CSV option', ['src/csv.php' => "<?php // csv\n"]);
        $this->assertSame('queued', $this->scanAndNote($gitId), 'the commit starts a run');
        $this->assertSame(['Add a CSV option'], $this->sectionLines($this->oneNoteRequest($standIn), 'COMMIT SUBJECTS'), 'the note covers the new commit only');
        $this->assertCount(3, $standIn->requests(), 'exactly one more request');
        $this->assertCount(1, $this->notesOf($gitId), 'exactly one note');
        $this->assertSame([], $this->notesOf($plainId, allowEmpty: true), 'none for the unchanged directory');
    }

    // ------------------------------------------------------------------

    /**
     * Give each fixture file a modification time one minute before the
     * frozen clock. The scan caps a newer modification time at the clock,
     * so a file stamped by the wall clock would make what the scan records
     * depend on when the suite runs relative to the frozen date.
     */
    private function writtenBeforeTheClock(string ...$paths): void
    {
        $at = Carbon::now('UTC')->subMinute()->getTimestamp();
        foreach ($paths as $path) {
            $this->assertTrue(touch($path, $at), 'premise: '.$path.' is stamped');
        }
        clearstatcache();
    }

    /** The description columns of $projectId's record. */
    private function descriptionOf(string $projectId): array
    {
        return array_intersect_key($this->projectRow($projectId), array_flip(['description', 'description_at', 'description_model', 'description_fingerprint']));
    }

    /**
     * The note state the change-notes migration leaves: every note column
     * null (the detached flag false) on every location row, no listing.
     */
    private function asBeforeTheUpgrade(): void
    {
        $values = array_fill_keys(self::NOTE_COLUMNS, null);
        $values['note_base_detached'] = false;
        $updated = DB::table('project_portfolio_locations')->update($values);
        $this->assertGreaterThan(0, $updated, 'premise: there are location rows to upgrade');
        DB::table('project_portfolio_note_listings')->delete();

        foreach (DB::table('project_portfolio_locations')->pluck('project_id') as $projectId) {
            $this->assertNoteColumns((string) $projectId, ['note_base_fingerprint' => null, 'note_seen_fingerprint' => null], context: 'premise: ');
        }
    }

    /** The location columns the scan itself keeps (not the bookkeeping of when it ran). */
    private function scanColumns(string $projectId): array
    {
        $row = $this->locationRow($projectId);

        return array_intersect_key($row, array_flip([
            'path', 'path_hash', 'holder_epoch', 'fingerprint', 'uncommitted_fingerprint', 'head_oid',
            'material_fingerprint', 'coalesced_publish_at', 'error_code', 'error_message', 'consecutive_failures',
            'describe_attempt_id', 'describe_attempted_at', 'describe_failed_at', 'describe_reason',
        ]));
    }
}
