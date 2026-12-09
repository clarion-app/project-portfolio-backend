<?php

namespace Tests\Feature\Bridge;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * A checked project whose files have languages is published with its
 * language list, and another node applies that item through the real
 * `datastream:new-block` and stores the same list: the published row
 * carries the list in the form the table stores it, not as a nested array
 * the replication's raw statement cannot bind.
 */
class LanguagesReplicationTest extends TestCase
{
    use ScanChecks;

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
    public function a_project_with_languages_replicates_through_the_real_new_block(): void
    {
        $bridge = $this->enableRecordingBridge();
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/main.php', '<?php');
        file_put_contents($dir.'/README.md', "Code.\n");
        $id = $this->addAndCheck($dir);

        $checked = $this->projectRow($id);
        $languages = json_decode((string) $checked['languages'], true);
        $this->assertNotEmpty($languages, 'premise: the check found languages');

        $items = array_values(array_filter(
            $bridge->published,
            static fn (array $item): bool => $item['stream'] === 'project_portfolio_projects'
        ));
        $this->assertNotEmpty($items, 'premise: the check published the record');
        $last = $items[count($items) - 1];

        // The other node's copy: the record as it was before the check.
        DB::table('project_portfolio_projects')->where('id', $id)->update(['languages' => null]);

        (new ReplicatesRows($this, $bridge))->applyRaw($last['raw']);

        $this->assertSame($languages, json_decode((string) $this->projectRow($id)['languages'], true), 'the other node stores the same list');
        $this->assertSame($checked, $this->projectRow($id), 'the replicated row equals the published one');
    }
}
