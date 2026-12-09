<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The scan stores the fingerprint of a project's README and manifests on
 * this node's location after every successful check, through the real
 * path (add over HTTP, the queued check, `project-portfolio:scan`). It
 * covers README and manifest content only: commits, branches, uncommitted
 * work and other files do not change it; secret, ignored and linked files
 * are not part of it; the same content at two paths gives the same value.
 * An empty listing stores null. Error and missing outcomes leave it as it
 * was. The scan never writes a description and publishes nothing more
 * than before.
 */
class MaterialFingerprintTest extends TestCase
{
    use ScanChecks;

    private const HEX64 = '/^[0-9a-f]{64}$/';

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_successful_check_stores_the_fingerprint_of_the_readme_and_manifests(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "# Tool\nIt does things.\n");
        file_put_contents($dir.'/composer.json', '{"name":"vendor/tool"}');
        file_put_contents($dir.'/package.json', '{"name":"tool"}');
        mkdir($dir.'/src');
        file_put_contents($dir.'/src/a.php', '<?php');
        $this->fixtures->commit($dir, 'second');

        $id = $this->addAndCheck($dir);

        $this->assertSame(
            $this->expected($dir, 'README.md', ['composer.json', 'package.json']),
            $this->stored($id),
        );
    }

    #[Test]
    public function a_project_with_files_but_no_readme_or_manifest_has_the_fingerprint_of_nothing(): void
    {
        $dir = $this->fixtures->plainDir('code');
        mkdir($dir.'/src');
        file_put_contents($dir.'/src/main.c', 'int main(){}');

        $id = $this->addAndCheck($dir);

        $this->assertSame($this->expected($dir, null, []), $this->stored($id));
        $this->assertMatchesRegularExpression(self::HEX64, (string) $this->stored($id));
    }

    #[Test]
    public function an_empty_listing_stores_null(): void
    {
        $dir = $this->fixtures->plainDir('empty');
        $id = $this->addAndCheck($dir);
        $this->assertNull($this->stored($id), 'an empty directory has no material fingerprint');

        file_put_contents($dir.'/README.md', 'Now there is something.');
        $this->dueScan($id);
        $this->assertSame($this->expected($dir, 'README.md', []), $this->stored($id), 'a file appears: the fingerprint is stored');

        unlink($dir.'/README.md');
        $this->dueScan($id);
        $this->assertNull($this->stored($id), 'the listing is empty again: null');
        $this->assertNull($this->locationRow($id)['error_code'], 'premise: the checks succeeded');
    }

    #[Test]
    public function the_same_readme_and_manifests_at_two_paths_give_the_same_value(): void
    {
        $git = $this->fixtures->gitRepo('one', 'README.md', "Same text.\n");
        file_put_contents($git.'/composer.json', '{"name":"same/same"}');
        file_put_contents($git.'/main.py', 'print(1)');
        $this->fixtures->commit($git, 'one');

        $plain = $this->fixtures->plainDir('elsewhere/two');
        file_put_contents($plain.'/README.md', "Same text.\n");
        file_put_contents($plain.'/composer.json', '{"name":"same/same"}');
        file_put_contents($plain.'/other.txt', 'different listing');

        $user = $this->makeUser();
        $first = $this->addAndCheck($git, $user);
        $second = $this->addAndCheck($plain, $user);

        $this->assertMatchesRegularExpression(self::HEX64, (string) $this->stored($first));
        $this->assertSame($this->stored($first), $this->stored($second));
    }

    #[Test]
    public function commits_branches_uncommitted_work_and_new_top_level_files_do_not_change_it(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "# Tool\n");
        file_put_contents($dir.'/composer.json', '{"name":"vendor/tool"}');
        mkdir($dir.'/src');
        file_put_contents($dir.'/src/a.php', '<?php // a');
        $this->fixtures->commit($dir, 'second');
        $id = $this->addAndCheck($dir);
        $value = $this->stored($id);
        $this->assertSame($this->expected($dir, 'README.md', ['composer.json']), $value);

        file_put_contents($dir.'/src/b.php', '<?php // b');
        $this->fixtures->commit($dir, 'a new commit');
        $this->dueScan($id);
        $this->assertSame($value, $this->stored($id), 'a new commit');

        $this->fixtures->branch($dir, 'feature');
        $this->fixtures->checkout($dir, 'feature');
        $this->dueScan($id);
        $this->assertSame('feature', $this->projectRow($id)['git_branch'], 'premise: the branch switch was seen');
        $this->assertSame($value, $this->stored($id), 'a branch switch');

        file_put_contents($dir.'/src/a.php', '<?php // edited, not committed');
        $this->dueScan($id);
        $this->assertSame($value, $this->stored($id), 'uncommitted work');

        file_put_contents($dir.'/NOTES.txt', 'new top-level file');
        $this->dueScan($id);
        $this->assertSame($value, $this->stored($id), 'a new top-level file');
        $this->assertNull($this->locationRow($id)['error_code'], 'premise: the checks succeeded');
    }

    #[Test]
    public function a_readme_or_manifest_content_change_changes_it(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "# Tool\n");
        file_put_contents($dir.'/composer.json', '{"name":"vendor/tool"}');
        $this->fixtures->commit($dir, 'second');
        $id = $this->addAndCheck($dir);
        $first = $this->stored($id);
        $this->assertMatchesRegularExpression(self::HEX64, (string) $first);

        file_put_contents($dir.'/README.md', "# Tool\nNow with a paragraph.\n");
        $this->fixtures->commit($dir, 'readme');
        $this->dueScan($id);
        $second = $this->stored($id);
        $this->assertNotSame($first, $second, 'a README change');
        $this->assertSame($this->expected($dir, 'README.md', ['composer.json']), $second);

        file_put_contents($dir.'/composer.json', '{"name":"vendor/tool","description":"x"}');
        $this->dueScan($id); // uncommitted: the working tree is what is read
        $third = $this->stored($id);
        $this->assertNotSame($second, $third, 'a manifest change');
        $this->assertSame($this->expected($dir, 'README.md', ['composer.json']), $third);
    }

    #[Test]
    public function it_is_stored_when_the_bridged_difference_is_held_by_coalescing(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "First.\n");
        $id = $this->addAndCheck($dir);

        // A coalescible change opens the hour (saved).
        $t1 = Carbon::now('UTC')->addMinutes(20);
        Carbon::setTestNow($t1);
        file_put_contents($dir.'/work.txt', 'v1');
        $this->runScan();
        $opened = $this->locationRow($id);
        $this->assertNotNull($opened['coalesced_publish_at'], 'premise: the hour is open');
        $record = $this->projectRow($id);

        // An uncommitted README edit inside the hour: held.
        $t2 = $t1->copy()->addMinutes(20);
        Carbon::setTestNow($t2);
        file_put_contents($dir.'/README.md', "Second, longer.\n");
        touch($dir.'/README.md', $t2->getTimestamp());
        $this->runScan();
        $held = $this->locationRow($id);
        $this->assertSame($opened['fingerprint'], $held['fingerprint'], 'premise: the difference was held');
        $this->assertSame($record['git_uncommitted'], $this->projectRow($id)['git_uncommitted'], 'premise: the record was not saved');
        $this->assertSame($t2->toDateTimeString(), Carbon::parse($held['last_checked_at'])->toDateTimeString(), 'premise: the check ran');

        $this->assertSame($this->expected($dir, 'README.md', []), $held['material_fingerprint'], 'the held check stores the new material fingerprint');
    }

    #[Test]
    public function error_and_missing_outcomes_leave_it_unchanged(): void
    {
        $user = $this->makeUser();

        // Relocated: the directory replaced by a link to a changed copy.
        $relocated = $this->fixtures->gitRepo('relocated', 'README.md', "Before.\n");
        $relocatedId = $this->addAndCheck($relocated, $user);
        $before = $this->stored($relocatedId);
        $this->assertMatchesRegularExpression(self::HEX64, (string) $before);
        rename($relocated, $relocated.'-moved');
        file_put_contents($relocated.'-moved/README.md', "After.\n");
        symlink($relocated.'-moved', $relocated);
        $this->dueScan($relocatedId);
        $this->assertSame('relocated', $this->locationRow($relocatedId)['error_code'], 'premise: the check failed');
        $this->assertSame($before, $this->stored($relocatedId), 'an error outcome');

        // Outside the allowed roots.
        $outside = $this->fixtures->plainDir('outside');
        file_put_contents($outside.'/README.md', "Before.\n");
        $outsideId = $this->addAndCheck($outside, $user);
        $before = $this->stored($outsideId);
        $this->assertMatchesRegularExpression(self::HEX64, (string) $before);
        file_put_contents($outside.'/README.md', "After.\n");
        $this->allowRoots($this->fixtures->plainDir('narrow'));
        $this->dueScan($outsideId);
        $this->assertSame('outside_allowed', $this->locationRow($outsideId)['error_code'], 'premise: the check failed');
        $this->assertSame($before, $this->stored($outsideId), 'an error outcome');
        $this->allowRoots($this->fixtures->root());

        // Missing: the directory renamed away.
        $missing = $this->fixtures->plainDir('missing');
        file_put_contents($missing.'/README.md', "Before.\n");
        $missingId = $this->addAndCheck($missing, $user);
        $before = $this->stored($missingId);
        $this->assertMatchesRegularExpression(self::HEX64, (string) $before);
        rename($missing, $missing.'-away');
        $this->dueScan($missingId);
        $this->assertTrue((bool) $this->projectRow($missingId)['missing'], 'premise: the project is missing');
        $this->assertSame($before, $this->stored($missingId), 'a missing outcome');
    }

    #[Test]
    public function secret_ignored_and_linked_readmes_are_not_part_of_it(): void
    {
        $user = $this->makeUser();

        // A secret file's content is not part of it.
        $secret = $this->fixtures->gitRepo('secret', 'README.md', "Readme.\n");
        file_put_contents($secret.'/.env', 'TOKEN=first');
        $secretId = $this->addAndCheck($secret, $user);
        $this->assertSame($this->expected($secret, 'README.md', []), $this->stored($secretId));
        file_put_contents($secret.'/.env', 'TOKEN=second, longer');
        $this->dueScan($secretId);
        $this->assertSame($this->expected($secret, 'README.md', []), $this->stored($secretId), 'a .env change');

        // An ignored README.md is passed over for the listed README.txt.
        $ignored = $this->fixtures->gitRepo('ignored', '.gitignore', "README.md\n");
        file_put_contents($ignored.'/README.md', 'IGNORED README');
        file_put_contents($ignored.'/README.txt', "The listed one.\n");
        $this->fixtures->commit($ignored, 'readme');
        $ignoredId = $this->addAndCheck($ignored, $user);
        $this->assertSame($this->expected($ignored, 'README.txt', []), $this->stored($ignoredId), 'an ignored README');

        // A README.md that is a link (outside, then inside) is passed over for README.rst.
        $outsideFile = $this->fixtures->plainDir('elsewhere').'/notes.md';
        file_put_contents($outsideFile, 'OUTSIDE CONTENT');
        $linked = $this->fixtures->plainDir('linked');
        symlink($outsideFile, $linked.'/README.md');
        file_put_contents($linked.'/README.rst', "The regular one.\n");
        $linkedId = $this->addAndCheck($linked, $user);
        $this->assertSame($this->expected($linked, 'README.rst', []), $this->stored($linkedId), 'a README link out of the project');

        unlink($linked.'/README.md');
        mkdir($linked.'/docs');
        file_put_contents($linked.'/docs/intro.md', 'INSIDE CONTENT');
        symlink('docs/intro.md', $linked.'/README.md');
        $this->dueScan($linkedId);
        $this->assertSame($this->expected($linked, 'README.rst', []), $this->stored($linkedId), 'a README link inside the project');
    }

    #[Test]
    public function the_scan_writes_no_description_and_publishes_nothing_new(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "MATERIAL-ONLY-TOKEN-7f3a\n");
        file_put_contents($dir.'/composer.json', '{"name":"vendor/tool"}');
        $this->fixtures->commit($dir, 'second');
        $id = $this->addAndCheck($dir);
        $value = $this->stored($id);
        $this->assertMatchesRegularExpression(self::HEX64, (string) $value);
        $published = count($bridge->published);

        // An unchanged check publishes nothing and keeps the value.
        $this->dueScan($id);
        $this->assertSame($published, count($bridge->published), 'an unchanged check publishes nothing');
        $this->assertSame($value, $this->stored($id));

        // A location checked before fingerprints existed (null) gets one on
        // its next unchanged check, which still publishes nothing.
        DB::table('project_portfolio_locations')->where('project_id', $id)->update(['material_fingerprint' => null]);
        $this->dueScan($id);
        $this->assertSame($published, count($bridge->published), 'storing the fingerprint publishes nothing');
        $this->assertSame($value, $this->stored($id));

        $record = $this->projectRow($id);
        foreach (['description', 'description_at', 'description_model', 'description_fingerprint'] as $column) {
            $this->assertNull($record[$column], "the scan does not write {$column}");
        }
        foreach ($bridge->payloadsFor('project_portfolio_projects') as $payload) {
            foreach (['description', 'description_at', 'description_model', 'description_fingerprint'] as $column) {
                $this->assertFalse(isset($payload['tableData'][$column]), "no published {$column}");
            }
        }
        $this->assertStringNotContainsString('MATERIAL-ONLY-TOKEN-7f3a', $bridge->allPayloadText(), 'no material is published');
        $this->assertStringNotContainsString((string) $value, $bridge->allPayloadText(), 'the per-node fingerprint is not published');
    }

    // ------------------------------------------------------------------

    /** This node's stored material fingerprint for $projectId. */
    private function stored(string $projectId): ?string
    {
        return $this->locationRow($projectId)['material_fingerprint'];
    }

    /**
     * The fingerprint of the named README (its leading 64 KiB) and
     * manifests in $dir: SHA-256 over the domain tag, then each part's
     * name, byte length and bytes, NUL-separated.
     *
     * @param list<string> $manifests
     */
    private function expected(string $dir, ?string $readme, array $manifests): string
    {
        $fields = ['project-portfolio/material/v1'];
        foreach (array_merge($readme === null ? [] : [$readme], $manifests) as $name) {
            $bytes = file_get_contents($dir.'/'.$name);
            $this->assertNotFalse($bytes, "premise: {$name} is readable");
            if ($name === $readme) {
                $bytes = substr($bytes, 0, 65536);
            }
            array_push($fields, $name, (string) strlen($bytes), $bytes);
        }

        return hash('sha256', implode("\0", $fields));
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
