<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\MultiChain\Facades\MultiChain;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * The description on the bridge (recording bridge): a description is
 * published as exactly one item of the project record, carrying the four
 * description columns and nothing per node or from the material; a failed
 * attempt publishes nothing; a publish that throws leaves no description,
 * records its sentence, releases the lane and fails no job. Replicated
 * through the real `datastream:new-block`, another node shows the
 * description (pending only while it has none), and a node that missed
 * several saves shows the latest once it applies them in order.
 */
class DescriptionBridgeTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private const STREAM = 'project_portfolio_projects';

    private const MATERIAL_TOKEN = 'MATERIAL-TOKEN-4c7e19';

    private const DESCRIPTION_COLUMNS = ['description', 'description_at', 'description_model', 'description_fingerprint'];

    private const PER_NODE_COLUMNS = [
        'material_fingerprint', 'describe_attempt_id', 'describe_attempted_at', 'describe_failed_at', 'describe_reason',
        'run_id', 'run_sent', 'run_budget', 'queued_token', 'attempt_id', 'attempt_until', 'backoff_until', 'counted_at',
    ];

    private ProjectFixtures $fixtures;

    private string $dir;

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
    public function a_description_publishes_exactly_one_item_with_the_description_columns_only(): void
    {
        $id = $this->checkedProject();
        [$s] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests(), 'premise: one request');

        $items = $this->portfolioItems($bridge);
        $this->assertCount(1, $items, 'exactly one item from this package');
        $this->assertSame(self::STREAM, $items[0]['stream']);
        $data = $items[0]['entry']['tableData'] ?? [];
        $this->assertSame($id, $data['id'] ?? null);
        foreach (self::DESCRIPTION_COLUMNS as $column) {
            $this->assertArrayHasKey($column, $data, "the item carries {$column}");
            $this->assertNotNull($data[$column], "{$column} is set");
        }
        $this->assertSame('A finch tool.', $data['description']);
        $this->assertSame('model-one', $data['description_model']);
        $this->assertSame($this->locationRow($id)['material_fingerprint'], $data['description_fingerprint'], 'the fingerprint of the material sent');
        foreach (self::PER_NODE_COLUMNS as $column) {
            $this->assertArrayNotHasKey($column, $data, "no per-node {$column}");
        }
        $this->assertStringNotContainsString(self::MATERIAL_TOKEN, $bridge->allPayloadText(), 'no material in any payload');
    }

    #[Test]
    public function a_failed_attempt_publishes_nothing(): void
    {
        $id = $this->checkedProject();
        [$s] = $this->chosenStandIn([ModelStandIn::status(500)]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame('queued', $this->describeAndWork());

        $this->assertCount(1, $s->requests(), 'premise: one request');
        $this->assertNotNull($this->locationRow($id)['describe_reason'], 'premise: the attempt failed');
        $this->assertSame([], $this->portfolioItems($bridge), 'nothing published');
    }

    #[Test]
    public function a_publish_that_throws_stores_no_description_and_releases_the_lane(): void
    {
        $id = $this->checkedProject();
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Never stored.')]);
        $this->enableRecordingBridge();
        $failing = $this->failingBridge();

        $this->assertSame('queued', $this->describeAndWork());

        $this->assertCount(1, $s->requests(), 'premise: the answer arrived');
        $this->assertGreaterThan(0, $failing->attempts, 'premise: the save tried to publish');
        $this->assertNull($this->projectRow($id)['description'], 'no description stored');
        $location = $this->locationRow($id);
        $this->assertSame('The description could not be saved.', $location['describe_reason']);
        $this->assertNotNull($location['describe_failed_at']);
        $this->assertNull($location['describe_attempt_id']);
        $lane = $this->lane();
        $this->assertNull($lane['attempt_id'], 'the lane is released');
        $this->assertSame('save_failed', $lane['run_end_reason']);
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    #[Test]
    public function a_save_that_throws_is_logged_by_its_class_name_only(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });

        $this->checkedProject();
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Never stored.')]);
        $this->enableRecordingBridge();
        $failing = $this->failingBridge();

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests(), 'premise: the answer arrived');
        $this->assertGreaterThan(0, $failing->attempts, 'premise: the save tried to publish');
        $this->assertSame('save_failed', $this->lane()['run_end_reason'], 'premise: the save failed');

        $ours = array_values(array_filter(
            $logged,
            static fn (array $entry): bool => str_starts_with($entry['message'], 'project-portfolio:'),
        ));
        $this->assertCount(1, $ours, 'the failed save leaves one log line');
        $this->assertSame('warning', $ours[0]['level']);
        $this->assertSame(['exception'], array_keys($ours[0]['context']), 'only the exception class is logged');
        $this->assertTrue(class_exists($ours[0]['context']['exception']), 'the context names an exception class');
        $this->assertStringNotContainsString('Never stored.', json_encode($ours[0]), 'nothing of the answer is logged');
    }

    #[Test]
    public function another_node_shows_the_replicated_description_and_is_pending_only_without_one(): void
    {
        $id = $this->checkedProject();
        $owner = User::find($this->projectRow($id)['user_id']);
        $beforeDescription = $this->projectRow($id);
        [$s] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests(), 'premise: one request');
        $items = $this->portfolioItems($bridge);
        $this->assertNotEmpty($items, 'premise: the description was published');

        // Node B's copy of the record, as it was before the item arrived.
        $this->restoreRecord($beforeDescription);
        $this->asNode(self::NODE_B);
        $onB = $this->shownProject($id, $owner);
        $this->assertFalse($onB['held_here'], 'premise: B does not hold it');
        $this->assertNull($onB['description']);
        $this->assertTrue($onB['summary_pending'], 'no description and neither paused nor missing: pending');
        $this->assertNull($onB['summary_pending_reason'], 'no reason on a node that does not hold it');

        $replicates = new ReplicatesRows($this, $bridge);
        foreach ($items as $item) {
            $replicates->applyRaw($item['raw']);
        }

        $onB = $this->shownProject($id, $owner);
        $this->assertSame('A finch tool.', $onB['description']['text'] ?? null, 'B shows the description');
        $this->assertSame('model-one', $onB['description']['model']);
        $this->assertFalse($onB['summary_pending']);
        $this->assertNull($onB['summary_pending_reason']);
    }

    #[Test]
    public function a_node_that_missed_several_saves_shows_the_latest_once_it_applies_them_in_order(): void
    {
        $id = $this->checkedProject();
        $owner = User::find($this->projectRow($id)['user_id']);
        $beforeDescription = $this->projectRow($id);
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First.'), ModelStandIn::ok('Second.'), ModelStandIn::ok('Third.')]);
        $bridge = $this->enableRecordingBridge();

        $at = Carbon::now('UTC')->addMinute()->startOfSecond();
        Carbon::setTestNow($at);
        $this->assertSame('queued', $this->describeAndWork());
        foreach (['second', 'third'] as $version) {
            $at = $at->copy()->addHours(25);
            file_put_contents($this->dir.'/README.md', "The finch tool, {$version} version.\n");
            $this->scanAt($at, $id);
            $this->settleNoteStartingPoints();
            $this->assertSame('queued', $this->describeAndWork());
        }
        $this->assertCount(3, $s->requests(), 'premise: three descriptions');
        $this->assertSame('Third.', $this->projectRow($id)['description']);
        $held = $this->portfolioItems($bridge);

        // Node B was offline for all of them: its copy is the record before
        // the first description; the held-back items then arrive in order.
        $this->restoreRecord($beforeDescription);
        $replicates = new ReplicatesRows($this, $bridge);
        foreach ($held as $item) {
            $replicates->applyRaw($item['raw']);
        }

        $this->asNode(self::NODE_B);
        $onB = $this->shownProject($id, $owner);
        $this->assertSame('Third.', $onB['description']['text'] ?? null, 'B shows the latest description');
        $this->assertFalse($onB['summary_pending']);
    }

    // ------------------------------------------------------------------

    /** A checked plain project with a README holding the material token. */
    private function checkedProject(): string
    {
        $this->dir = $this->fixtures->plainDir('finch');
        file_put_contents($this->dir.'/README.md', 'The finch tool. '.self::MATERIAL_TOKEN."\n");

        return $this->addAndCheck($this->dir);
    }

    /** @return list<array{stream: string, key: string, entry: array|null, raw: string}> the items on this package's streams */
    private function portfolioItems(RecordingMultiChain $bridge): array
    {
        return array_values(array_filter(
            $bridge->published,
            static fn (array $item): bool => str_starts_with($item['stream'], 'project_portfolio')
        ));
    }

    /** Put the shared record back to $row (another node's older copy of it). */
    private function restoreRecord(array $row): void
    {
        DB::table('project_portfolio_projects')->where('id', $row['id'])->update($row);
    }

    /**
     * Replace the recording bridge with one whose publish to the project
     * stream throws, as an unreachable chain would.
     */
    private function failingBridge(): RecordingMultiChain
    {
        $failing = new class () extends RecordingMultiChain {
            public int $attempts = 0;

            public function publish($stream, $key, $value)
            {
                if ($stream === 'project_portfolio_projects') {
                    $this->attempts++;
                    throw new RuntimeException('the chain is unreachable');
                }

                return parent::publish($stream, $key, $value);
            }
        };
        $this->app->singleton('multichain', fn () => $failing);
        MultiChain::clearResolvedInstance('multichain');

        return $failing;
    }
}
