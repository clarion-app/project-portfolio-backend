<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Describe\Material;
use ClarionApp\ProjectPortfolio\Describe\MaterialOutcome;
use ClarionApp\ProjectPortfolio\Describe\MaterialReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * `MaterialReader::read()` on real directories added and checked through
 * the real path: exactly the allowed material (the README by preference,
 * the manifests in their fixed order, the top-level names, up to 20
 * commit subjects), within its bounds, cleaned, and nothing else. Secret,
 * ignored and linked files and FIFOs are never read. A gate failure or a
 * vanished directory is refused with its fixed sentence; an empty listing
 * is nothing to describe. Read-only.
 *
 * The journey half drives the describe run against a stand-in: a project
 * with only a listing is described from it; an empty directory is never
 * requested and not pending; a listing emptied, or a directory removed,
 * between the scan and the job makes no request, is not counted, and is
 * not picked again in that run.
 */
class MaterialTest extends TestCase
{
    use QuietNotes;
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

    /** @return array<string, array{0: list<string>, 1: ?string}> */
    public static function readmeChoices(): array
    {
        return [
            'README.md first, case-insensitive' => [['README', 'README.txt', 'readme.MD'], 'readme.MD'],
            'README.markdown before README.rst' => [['README.rst', 'README.markdown'], 'README.markdown'],
            'README.rst before README.org'      => [['README.org', 'Readme.rst'], 'Readme.rst'],
            'README.txt before README.adoc'     => [['README.adoc', 'README.txt'], 'README.txt'],
            'README.adoc before README.org'     => [['README.org', 'readme.adoc'], 'readme.adoc'],
            'README.org before README'          => [['README', 'README.org'], 'README.org'],
            'README alone'                      => [['README'], 'README'],
            'the first listed of two spellings' => [['readme.md', 'README.md'], 'README.md'],
            'only a nested README'              => [['docs/README.md'], null],
            'another name'                      => [['READ_ME.md', 'README.html'], null],
        ];
    }

    /** @param list<string> $files */
    #[DataProvider('readmeChoices')]
    #[Test]
    public function the_readme_is_chosen_by_preference_and_case_insensitively(array $files, ?string $chosen): void
    {
        $dir = $this->fixtures->plainDir('code');
        foreach ($files as $file) {
            @mkdir(dirname($dir.'/'.$file), 0700, true);
            file_put_contents($dir.'/'.$file, 'Content of '.$file);
        }
        file_put_contents($dir.'/main.c', 'int main(){}');

        $material = $this->readyMaterial($this->addAndCheck($dir));

        if ($chosen === null) {
            $this->assertNull($material->readme);
        } else {
            $this->assertSame(['name' => $chosen, 'text' => 'Content of '.$chosen], $material->readme);
        }
    }

    #[Test]
    public function the_manifests_come_in_the_fixed_order_within_their_bound_parsed_or_not(): void
    {
        $dir = $this->fixtures->plainDir('code');
        $contents = [
            'go.mod'         => "module x\n",
            'Cargo.toml'     => "[package]\nname = \"tool\"\n",
            'pyproject.toml' => "[project]\nname = \"tool\"\n",
            'package.json'   => '{"name":"tool"}',
            'composer.json'  => '{not json at all',
        ];
        foreach ($contents as $name => $text) {
            file_put_contents($dir.'/'.$name, $text);
        }
        file_put_contents($dir.'/Composer.JSON', 'not a manifest name');
        mkdir($dir.'/sub');
        file_put_contents($dir.'/sub/package.json', '{"name":"nested"}');
        $id = $this->addAndCheck($dir);

        $material = $this->readyMaterial($id);
        $this->assertSame([
            ['name' => 'composer.json', 'text' => '{not json at all'],
            ['name' => 'package.json', 'text' => '{"name":"tool"}'],
            ['name' => 'pyproject.toml', 'text' => "[project]\nname = \"tool\"\n"],
            ['name' => 'Cargo.toml', 'text' => "[package]\nname = \"tool\"\n"],
            ['name' => 'go.mod', 'text' => "module x\n"],
        ], $material->manifests, 'every top-level manifest, a malformed one included');

        config(['project-portfolio.manifest_max_bytes' => 20]);
        $names = array_column($this->readyMaterial($id)->manifests, 'name');
        $this->assertSame(['composer.json', 'package.json', 'go.mod'], $names, 'a manifest over manifest_max_bytes is skipped');
    }

    #[Test]
    public function the_top_level_names_are_listed_sorted_without_secret_or_ignored_names(): void
    {
        $dir = $this->fixtures->gitRepo('repo', '.gitignore', "debug.log\nbuild/\n");
        file_put_contents($dir.'/README.md', 'Readme');
        file_put_contents($dir.'/composer.json', '{}');
        mkdir($dir.'/src/b', 0700, true);
        file_put_contents($dir.'/src/a.php', '<?php');
        file_put_contents($dir.'/src/b/c.php', '<?php');
        $this->fixtures->commit($dir, 'second');
        file_put_contents($dir.'/.env', 'SECRET');
        file_put_contents($dir.'/id_rsa', 'KEY');
        file_put_contents($dir.'/server.pem', 'PEM');
        file_put_contents($dir.'/debug.log', 'ignored');
        mkdir($dir.'/build');
        file_put_contents($dir.'/build/out.txt', 'ignored');
        file_put_contents($dir.'/untracked.txt', 'listed');

        $material = $this->readyMaterial($this->addAndCheck($dir));

        $this->assertSame(['.gitignore', 'README.md', 'composer.json', 'src/', 'untracked.txt'], $material->names);
    }

    #[Test]
    public function at_most_200_names_are_listed_each_at_most_255_characters(): void
    {
        $dir = $this->fixtures->plainDir('many');
        for ($i = 0; $i < 250; $i++) {
            file_put_contents(sprintf('%s/f%03d.txt', $dir, $i), 'x');
        }
        $material = $this->readyMaterial($this->addAndCheck($dir));
        $expected = [];
        for ($i = 0; $i < 200; $i++) {
            $expected[] = sprintf('f%03d.txt', $i);
        }
        $this->assertSame($expected, $material->names, 'the first 200 in sorted order');

        $long = $this->fixtures->plainDir('long');
        mkdir($long.'/'.str_repeat('d', 255));
        file_put_contents($long.'/'.str_repeat('d', 255).'/file.txt', 'x');
        file_put_contents($long.'/'.str_repeat('f', 255), 'x');
        $names = $this->readyMaterial($this->addAndCheck($long))->names;
        $this->assertCount(2, $names);
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(255, mb_strlen($name), 'each name is cut to 255 characters');
        }
        $this->assertStringStartsWith(str_repeat('d', 200), $names[0]);
        $this->assertSame(str_repeat('f', 255), $names[1]);
    }

    #[Test]
    public function a_git_project_with_commits_gives_its_last_20_subjects(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', 'v0');
        for ($i = 1; $i <= 24; $i++) {
            file_put_contents($dir.'/README.md', 'v'.$i);
            $this->fixtures->commit($dir, sprintf("Change\x07 %02d", $i));
        }

        $material = $this->readyMaterial($this->addAndCheck($dir));

        $expected = [];
        for ($i = 24; $i >= 5; $i--) {
            $expected[] = sprintf('Change %02d', $i);
        }
        $this->assertSame($expected, $material->subjects, 'newest first, control characters removed');
    }

    #[Test]
    public function a_plain_directory_or_an_unborn_branch_has_no_subjects(): void
    {
        $plain = $this->fixtures->plainDir('plain');
        file_put_contents($plain.'/README.md', 'Plain');
        $plainMaterial = $this->readyMaterial($this->addAndCheck($plain));
        $this->assertSame([], $plainMaterial->subjects);
        $this->assertSame(['README.md'], $plainMaterial->names);

        $unborn = $this->fixtures->gitRepo('unborn', null);
        file_put_contents($unborn.'/README.md', 'Unborn');
        $unbornMaterial = $this->readyMaterial($this->addAndCheck($unborn));
        $this->assertSame('git', $this->projectRow($this->lastProjectId)['kind'], 'premise: a git project');
        $this->assertSame([], $unbornMaterial->subjects);
        $this->assertSame(['name' => 'README.md', 'text' => 'Unborn'], $unbornMaterial->readme);
    }

    #[Test]
    public function a_fifo_readme_is_absent_and_does_not_hang(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/main.c', 'int main(){}');
        $id = $this->addAndCheck($dir);
        $fifo = $this->fixtures->fifo($dir, 'README.md');

        // Should the reader open the FIFO, this writer releases it after 4 s,
        // so the test fails on time instead of hanging.
        $writer = new Process(['sh', '-c', 'sleep 4; : > '.escapeshellarg($fifo)]);
        $writer->start();
        try {
            $started = microtime(true);
            $outcome = MaterialReader::read(self::NODE_A, $id);
            $elapsed = microtime(true) - $started;
        } finally {
            $writer->stop(0);
        }

        $this->assertLessThan(3.0, $elapsed, 'the FIFO is never opened');
        $this->assertSame(MaterialOutcome::READY, $outcome->kind, (string) $outcome->message);
        $this->assertNull($outcome->material?->readme);
        $this->assertSame(['main.c'], $outcome->material?->names);
    }

    #[Test]
    public function a_readme_link_inside_or_outside_the_project_is_absent(): void
    {
        $outsideFile = $this->fixtures->plainDir('elsewhere').'/secret-notes.md';
        file_put_contents($outsideFile, 'OUTSIDE-TOKEN-91c2');

        $dir = $this->fixtures->plainDir('code');
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/intro.md', 'INSIDE-TOKEN-4d0e');
        symlink($outsideFile, $dir.'/README.md');
        $id = $this->addAndCheck($dir);

        $outside = $this->readyMaterial($id);
        $this->assertNull($outside->readme, 'a link out of the project');
        $this->assertStringNotContainsString('OUTSIDE-TOKEN-91c2', serialize($outside));
        $this->assertSame(['docs/'], $outside->names, 'the link is not listed');

        unlink($dir.'/README.md');
        symlink('docs/intro.md', $dir.'/README.md');
        $inside = $this->readyMaterial($id);
        $this->assertNull($inside->readme, 'a link inside the project');
        $this->assertStringNotContainsString('INSIDE-TOKEN-4d0e', serialize($inside));
    }

    #[Test]
    public function only_the_leading_part_of_a_large_readme_is_read(): void
    {
        $dir = $this->fixtures->plainDir('code');
        $readme = str_repeat("a line of readme text\n", 3000); // 66,000 bytes
        while (strlen($readme) < 1048576) {
            $readme .= 'TAIL-TOKEN-0b7e ';
        }
        file_put_contents($dir.'/README.md', $readme);
        $id = $this->addAndCheck($dir);

        $material = $this->readyMaterial($id);
        $this->assertSame(substr($readme, 0, 65536), $material->readme['text'] ?? null, 'the leading readme_max_bytes');
        $this->assertStringNotContainsString('TAIL-TOKEN-0b7e', serialize($material));

        config(['project-portfolio.readme_max_bytes' => 4096]);
        $this->assertSame(substr($readme, 0, 4096), $this->readyMaterial($id)->readme['text'] ?? null, 'the bound follows readme_max_bytes');
    }

    #[Test]
    public function a_binary_readme_is_replaced_never_sent_raw(): void
    {
        $dir = $this->fixtures->plainDir('code');
        $bytes = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\xff\xfe\xfd text\tkept\nhere \x01\x1b";
        file_put_contents($dir.'/README.md', $bytes);
        $id = $this->addAndCheck($dir);

        $text = $this->readyMaterial($id)->readme['text'] ?? null;

        $this->assertIsString($text);
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'), 'valid UTF-8');
        $this->assertStringContainsString("\u{FFFD}", $text, 'invalid bytes replaced with U+FFFD');
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F]/', $text, 'no control character but newline and tab');
        $this->assertStringContainsString("text\tkept\nhere", $text);
    }

    #[Test]
    public function secret_and_ignored_files_are_never_read(): void
    {
        $dir = $this->fixtures->gitRepo('repo', '.gitignore', "notes.log\nREADME.md\n");
        file_put_contents($dir.'/.env', 'ENV-TOKEN-5a1f');
        file_put_contents($dir.'/.env.local', 'ENV-TOKEN-5a1f');
        file_put_contents($dir.'/id_rsa', 'KEY-TOKEN-c3d9');
        file_put_contents($dir.'/notes.log', 'IGNORED-TOKEN-e8b2');
        file_put_contents($dir.'/README.md', 'IGNORED-README-TOKEN-17aa');
        file_put_contents($dir.'/README.txt', 'The listed README.');

        $material = $this->readyMaterial($this->addAndCheck($dir));
        $all = serialize($material);

        foreach (['ENV-TOKEN-5a1f', 'KEY-TOKEN-c3d9', 'IGNORED-TOKEN-e8b2', 'IGNORED-README-TOKEN-17aa'] as $token) {
            $this->assertStringNotContainsString($token, $all, $token);
        }
        $this->assertSame(['name' => 'README.txt', 'text' => 'The listed README.'], $material->readme);
        $this->assertSame(['.gitignore', 'README.txt'], $material->names);
    }

    #[Test]
    public function the_fingerprint_is_the_one_the_scan_stored_for_the_same_files(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "# Tool\x01\xff\n");
        file_put_contents($dir.'/package.json', '{"name":"tool"}');
        $this->fixtures->commit($dir, 'second');
        $id = $this->addAndCheck($dir);

        $stored = $this->locationRow($id)['material_fingerprint'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $stored, 'premise: the scan stored a fingerprint');
        $this->assertSame($stored, $this->readyMaterial($id)->fingerprint);
    }

    #[Test]
    public function changes_past_the_read_bounds_do_not_change_the_fingerprint(): void
    {
        $dir = $this->fixtures->plainDir('code');
        $readme = str_repeat('r', 70 * 1024);
        file_put_contents($dir.'/README.md', $readme);
        file_put_contents($dir.'/package.json', '{"name":"big","x":"'.str_repeat('p', 300 * 1024).'"}');
        file_put_contents($dir.'/composer.json', '{"name":"small"}');
        $id = $this->addAndCheck($dir);
        $first = $this->readyMaterial($id);
        $this->assertSame(['composer.json'], array_column($first->manifests, 'name'), 'the 300 KiB package.json is skipped');
        $scanFirst = $this->locationRow($id)['material_fingerprint'];
        $this->assertSame($scanFirst, $first->fingerprint);

        // Past 64 KiB of the README, and anywhere in the skipped manifest.
        file_put_contents($dir.'/README.md', substr_replace($readme, 'CHANGED', 68 * 1024, 7));
        file_put_contents($dir.'/package.json', '{"name":"big","x":"'.str_repeat('q', 300 * 1024).'"}');
        $this->assertSame($first->fingerprint, $this->readyMaterial($id)->fingerprint, 'the reader sees no change');
        $this->dueScan($id);
        $this->assertSame($scanFirst, $this->locationRow($id)['material_fingerprint'], 'the scan sees no change');

        // Within the first 64 KiB it does change.
        file_put_contents($dir.'/README.md', substr_replace($readme, 'CHANGED', 1024, 7));
        $this->assertNotSame($first->fingerprint, $this->readyMaterial($id)->fingerprint, 'a change the reader can see');
    }

    #[Test]
    public function a_gate_failure_is_refused_with_its_check_sentence(): void
    {
        $user = $this->makeUser();

        $outside = $this->fixtures->plainDir('outside');
        file_put_contents($outside.'/README.md', 'x');
        $outsideId = $this->addAndCheck($outside, $user);

        $moved = $this->fixtures->plainDir('moved');
        file_put_contents($moved.'/README.md', 'x');
        $movedId = $this->addAndCheck($moved, $user);
        rename($moved, $moved.'-away');
        symlink($moved.'-away', $moved);

        $this->assertRefused(
            $movedId,
            'relocated',
            'The project directory was moved or replaced by a link.',
        );

        $this->allowRoots($this->fixtures->plainDir('narrow'));
        $this->assertRefused(
            $outsideId,
            'outside_allowed',
            'The project path lies outside the locations this node allows.',
        );
    }

    #[Test]
    public function a_directory_that_no_longer_exists_is_refused_as_missing(): void
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/README.md', 'x');
        $id = $this->addAndCheck($dir);
        rename($dir, $dir.'-away');

        $this->assertRefused($id, 'directory_missing', 'The project directory could not be found.');
    }

    #[Test]
    public function an_empty_listing_is_nothing_to_describe(): void
    {
        $empty = $this->fixtures->plainDir('empty');
        $emptyId = $this->addAndCheck($empty);

        $secretOnly = $this->fixtures->plainDir('secret-only');
        file_put_contents($secretOnly.'/.env', 'SECRET');
        $secretOnlyId = $this->addAndCheck($secretOnly);

        $withFile = $this->fixtures->plainDir('with-file');
        file_put_contents($withFile.'/a.txt', 'a');
        $this->assertSame(MaterialOutcome::READY, MaterialReader::read(self::NODE_A, $this->addAndCheck($withFile))->kind, 'premise: a listed file is something to describe');

        foreach (['an empty directory' => $emptyId, 'only a secret file' => $secretOnlyId] as $label => $id) {
            $outcome = MaterialReader::read(self::NODE_A, $id);
            $this->assertSame(MaterialOutcome::NOTHING, $outcome->kind, $label);
            $this->assertNull($outcome->material, $label);
        }
    }

    #[Test]
    public function reading_writes_nothing(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', 'Readme');
        $id = $this->addAndCheck($dir);
        $location = $this->locationRow($id);
        $record = $this->projectRow($id);

        $this->readyMaterial($id);

        $this->assertSame($location, $this->locationRow($id));
        $this->assertSame($record, $this->projectRow($id));
    }


    // ---- the journey half: what the describe run does with the material ----

    #[Test]
    public function a_project_with_only_a_listing_is_described_from_the_listing_alone(): void
    {
        $dir = $this->fixtures->plainDir('bare-listing');
        file_put_contents($dir.'/main.c', 'int main(){}');
        mkdir($dir.'/lib');
        file_put_contents($dir.'/lib/util.c', 'int util(){}');
        $id = $this->addAndCheck($dir);
        [$s] = $this->chosenStandIn();

        $this->assertSame('queued', $this->describeAndWork());

        $requests = $s->requests();
        $this->assertCount(1, $requests, 'one request from the listing alone');
        $text = self::requestText($requests[0]);
        $this->assertStringContainsString("main.c", $text);
        $this->assertStringContainsString("lib/", $text);
        $this->assertStringNotContainsString('<<<BEGIN README', $text, 'no README section');
        $this->assertStringNotContainsString('RECENT COMMIT SUBJECTS', $text, 'no subjects section');
        $this->assertSame(ModelStandIn::DEFAULT_TEXT, $this->shownProject($id)['description']['text'] ?? null);
    }

    #[Test]
    public function an_empty_directory_is_never_requested_and_not_pending(): void
    {
        $id = $this->addAndCheck($this->fixtures->plainDir('empty'));
        $this->assertNull($this->locationRow($id)['material_fingerprint'], 'premise: nothing to describe');
        [$s] = $this->chosenStandIn();

        $this->assertSame('nothing', $this->describeAndWork());

        $this->assertSame([], $s->requests());
        $shown = $this->shownProject($id);
        $this->assertNull($shown['description']);
        $this->assertFalse($shown['summary_pending'], 'nothing to describe is not pending');
        $this->assertNull($shown['summary_pending_reason']);
    }

    #[Test]
    public function a_listing_emptied_between_the_scan_and_the_job_makes_no_request_and_is_not_picked_again(): void
    {
        [$emptied, $other] = $this->twoCheckedProjects();
        unlink($this->dirOf($emptied).'/a.txt');
        [$s] = $this->chosenStandIn();

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $requests = $s->requests();
        $this->assertCount(1, $requests, 'one request, for the other project only');
        $this->assertStringContainsString('OTHER-README', self::requestText($requests[0]));

        $location = $this->locationRow($emptied);
        $this->assertNull($location['material_fingerprint'], 'the fingerprint is cleared until the next scan');
        $this->assertNull($location['describe_failed_at'], 'not a failure');
        $this->assertNull($location['describe_reason']);
        $this->assertNull($location['describe_attempt_id'], 'the attempt is released');
        $this->assertSame([$other], DB::table('project_portfolio_description_requests')->pluck('project_id')->all(), 'only the sent request is counted');
        $lane = $this->lane();
        $this->assertSame(1, (int) $lane['run_sent'], 'the run counted one request');
        $this->assertSame('nothing', $lane['run_end_reason'], 'the run ended with nothing left, not by picking the emptied project again');

        $shown = $this->shownProject($emptied);
        $this->assertFalse($shown['summary_pending'], 'not pending');
        $this->assertNull($shown['description']);
        $this->assertNotNull($this->shownProject($other)['description'], 'the other project is described');

        // The next scan decides again.
        file_put_contents($this->dirOf($emptied).'/a.txt', 'back');
        $this->scanAt(null, $emptied);
        $this->settleNoteStartingPoints();
        $this->assertNotNull($this->locationRow($emptied)['material_fingerprint']);
        $this->assertTrue($this->shownProject($emptied)['summary_pending'], 'pending again once the scan sees material');
    }

    #[Test]
    public function a_directory_removed_between_the_scan_and_the_job_makes_no_request_and_is_not_picked_again(): void
    {
        [$removed, $other] = $this->twoCheckedProjects();
        rename($this->dirOf($removed), $this->dirOf($removed).'-away');
        [$s] = $this->chosenStandIn();

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $this->assertCount(1, $s->requests(), 'one request, for the other project only');
        $location = $this->locationRow($removed);
        $this->assertSame('The project directory could not be found.', $location['describe_reason']);
        $this->assertNotNull($location['describe_failed_at']);
        $this->assertNull($location['describe_attempt_id'], 'the attempt is released');
        $this->assertSame([$other], DB::table('project_portfolio_description_requests')->pluck('project_id')->all(), 'the refused attempt is not counted');
        $lane = $this->lane();
        $this->assertSame(1, (int) $lane['run_sent']);
        $this->assertSame('nothing', $lane['run_end_reason'], 'the removed project was not picked again in the run');

        $shown = $this->shownProject($removed);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'last_failed', 'message' => 'The project directory could not be found.'], $shown['summary_pending_reason']);

        // The next scan marks it missing, which is not pending.
        $this->scanAt(null, $removed);
        $this->assertTrue((bool) $this->projectRow($removed)['missing'], 'premise: the scan marked it missing');
        $this->assertFalse($this->shownProject($removed)['summary_pending']);
    }

    /**
     * Two checked plain projects: the first (a.txt only) added a second
     * before the second (a README), so the run picks the first first.
     *
     * @return array{0: string, 1: string}
     */
    private function twoCheckedProjects(): array
    {
        $start = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($start);
        $first = $this->fixtures->plainDir('first');
        file_put_contents($first.'/a.txt', 'a');
        $firstId = $this->addAndCheck($first);

        Carbon::setTestNow($start->copy()->addSecond());
        $second = $this->fixtures->plainDir('second');
        file_put_contents($second.'/README.md', 'OTHER-README');
        $secondId = $this->addAndCheck($second);

        Carbon::setTestNow($start->copy()->addSeconds(2));

        return [$firstId, $secondId];
    }

    private function dirOf(string $projectId): string
    {
        return (string) $this->locationRow($projectId)['path'];
    }

    // ------------------------------------------------------------------

    /** Read this node's material for $projectId; it must be ready. */
    private function readyMaterial(string $projectId): Material
    {
        $outcome = MaterialReader::read(self::NODE_A, $projectId);
        $this->assertSame(MaterialOutcome::READY, $outcome->kind, 'the material is ready ('.$outcome->code.': '.$outcome->message.')');
        $this->assertInstanceOf(Material::class, $outcome->material);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $outcome->material->fingerprint);

        return $outcome->material;
    }

    private function assertRefused(string $projectId, string $code, string $sentence): void
    {
        $outcome = MaterialReader::read(self::NODE_A, $projectId);

        $this->assertSame(MaterialOutcome::REFUSED, $outcome->kind);
        $this->assertSame($code, $outcome->code);
        $this->assertSame($sentence, $outcome->message);
        $this->assertNull($outcome->material);
    }

    /** Move the clock past the scan interval and run one sweep; the project must be checked. */
    private function dueScan(string $projectId): void
    {
        $now = Carbon::now('UTC')->addMinutes(16)->startOfSecond();
        Carbon::setTestNow($now);
        $this->runScan();
        $this->assertSame(
            $now->toDateTimeString(),
            Carbon::parse($this->locationRow($projectId)['last_checked_at'])->toDateTimeString(),
            'premise: the sweep checked the project'
        );
    }
}
