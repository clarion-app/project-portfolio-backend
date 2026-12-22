<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * Paused, missing, moved and removed projects, each reached through the
 * paths that existed before descriptions: pause and resume, a scan that
 * finds the directory gone, a move to another node or directory, a
 * removal, and a stale item replicated from the old holder, all over HTTP,
 * the scan command or `datastream:new-block`.
 *
 * - Paused or missing: no request, the description is kept, not pending;
 *   after a resume the next check decides.
 * - Moved to another node: the description travels with the record; the
 *   new node asks only when the material there differs, under its own
 *   setting, and shows `no_model` when it has none.
 * - During a request (the action is taken inside the job, after the
 *   model has answered and before the answer is recorded): a removal, a
 *   move away, a repoint, a pause or a scan that marks the project
 *   missing discards the answer; a newer description written meanwhile
 *   is never replaced; a setting changed meanwhile does not change the
 *   model the answer is stored under, and the next request uses the new
 *   one.
 */
class ProjectStatesTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    private User $owner;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $this->owner = $this->makeUser();
        $this->t0 = Carbon::now('UTC')->addMinute()->startOfSecond();
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    // ---- paused --------------------------------------------------------

    #[Test]
    public function a_paused_project_gets_no_request_keeps_its_description_and_is_not_pending_until_resumed(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('Second description.')]);
        [$id, $dir] = $this->describedProject('finch');

        // The README changes and the scan sees it: the project needs a new description.
        file_put_contents($dir.'/README.md', "The finch tool, rewritten.\n");
        $this->scanAt($this->t0->copy()->addHours(25), $id);
        $this->settleNoteStartingPoints();
        $this->assertTrue($this->shownProject($id)['summary_pending'], 'premise: pending after the README change');

        $pause = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause'));
        $pause->assertStatus(200);
        $this->assertFalse($pause->json('summary_pending'), 'the pause answer shows it not pending');
        $this->assertNull($pause->json('summary_pending_reason'));

        $this->assertSame('nothing', $this->describeAndWork(), 'a paused project is not a candidate');
        $this->assertCount(1, $s->requests(), 'no request for a paused project');
        $shown = $this->shownProject($id);
        $this->assertSame('First description.', $shown['description']['text'], 'the description is kept');
        $this->assertFalse($shown['summary_pending'], 'a paused project is not pending');
        $this->assertNull($shown['summary_pending_reason']);

        // A later scan while paused changes nothing.
        $this->scanAt($this->t0->copy()->addHours(26));
        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(1, $s->requests());

        // Resume: the check it queues decides.
        $resume = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/resume'));
        $resume->assertStatus(202);
        $this->workUntilEmpty();
        $shown = $this->shownProject($id);
        $this->assertTrue($shown['summary_pending'], 'pending again once resumed and checked');
        $this->assertSame('waiting', $shown['summary_pending_reason']['code']);

        $this->assertSame('queued', $this->describeAndWork());
        $requests = $s->requests();
        $this->assertCount(2, $requests, 'one request after the resume');
        $this->assertStringContainsString('rewritten', self::requestText($requests[1]));
        $this->assertSame('Second description.', $this->shownProject($id)['description']['text']);
    }

    // ---- missing -------------------------------------------------------

    #[Test]
    public function a_missing_project_gets_no_request_keeps_its_description_and_is_not_pending(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.')]);
        [$id, $dir] = $this->describedProject('finch');

        file_put_contents($dir.'/README.md', "The finch tool, rewritten.\n");
        $this->scanAt($this->t0->copy()->addHours(25), $id);
        $this->settleNoteStartingPoints();
        $this->assertTrue($this->shownProject($id)['summary_pending'], 'premise: pending after the README change');

        rename($dir, $dir.'-gone');
        $this->scanAt($this->t0->copy()->addHours(25)->addMinutes(16), $id);
        $this->assertTrue((bool) $this->projectRow($id)['missing'], 'premise: the scan marked it missing');

        $this->assertSame('nothing', $this->describeAndWork(), 'a missing project is not a candidate');
        $this->assertCount(1, $s->requests(), 'no request for a missing project');
        $shown = $this->shownProject($id);
        $this->assertSame('First description.', $shown['description']['text'], 'the description is kept');
        $this->assertFalse($shown['summary_pending'], 'a missing project is not pending');
        $this->assertNull($shown['summary_pending_reason']);
    }

    // ---- moved to another node or directory ---------------------------

    #[Test]
    public function moved_to_another_node_with_the_same_readme_it_keeps_its_description_and_gets_no_request(): void
    {
        [$sa] = $this->chosenStandIn([ModelStandIn::ok('First description.')]);
        [$id] = $this->describedProject('finch');
        $sb = $this->chosenOnB(['Described on B.']);

        $dirB = $this->projectDir('finch-on-b', "The finch tool.\n", ['b-only.txt' => 'other files differ']);
        Carbon::setTestNow($this->t0->copy()->addHours(25));
        $this->moveTo(self::NODE_B, $id, $dirB);

        $this->asNode(self::NODE_B);
        $this->assertSame(
            $this->projectRow($id)['description_fingerprint'],
            $this->locationRow($id, self::NODE_B)['material_fingerprint'],
            'premise: B\'s check found the material the description was written from'
        );
        $shown = $this->shownProject($id);
        $this->assertTrue($shown['held_here'], 'premise: B holds it');
        $this->assertSame('First description.', $shown['description']['text'], 'the description travels with the record');
        $this->assertSame('model-one', $shown['description']['model']);
        $this->assertFalse($shown['summary_pending'], 'not pending on B');

        $this->assertSame('nothing', $this->describeAndWork(), 'B has nothing to describe');
        $this->scanOnB($this->t0->copy()->addHours(50), $id);
        $this->assertSame('nothing', $this->describeAndWork(), 'nor after its next scan');
        $this->assertCount(0, $sb->requests(), 'no request from B');
        $this->assertCount(1, $sa->requests(), 'no request from A');
        $this->assertSame('First description.', $this->shownProject($id)['description']['text']);

        // The old node shows the shared description and is not asked.
        $this->asNode(self::NODE_A);
        $onA = $this->shownProject($id);
        $this->assertFalse($onA['held_here']);
        $this->assertFalse($onA['summary_pending']);
        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(1, $sa->requests());
    }

    #[Test]
    public function moved_to_another_node_with_a_different_readme_it_is_described_there_under_that_nodes_setting(): void
    {
        [$sa] = $this->chosenStandIn([ModelStandIn::ok('First description.')]);
        [$id] = $this->describedProject('finch');
        $sb = $this->chosenOnB(['Described on B.']);

        // Moved 20 minutes after its description: B waits for the hour, read from the shared time.
        $dirB = $this->projectDir('finch-on-b', "The finch tool, as it lives on B.\n");
        Carbon::setTestNow($this->t0->copy()->addMinutes(20));
        $this->moveTo(self::NODE_B, $id, $dirB);

        $this->asNode(self::NODE_B);
        $shown = $this->shownProject($id);
        $this->assertTrue($shown['summary_pending'], 'pending on B');
        $this->assertSame('once_an_hour', $shown['summary_pending_reason']['code']);
        $this->assertTrue(
            $this->t0->copy()->addHour()->equalTo(Carbon::parse($shown['summary_pending_reason']['eligible_at'])),
            'eligible an hour after the description written on A'
        );
        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(0, $sb->requests());

        $this->scanOnB($this->t0->copy()->addMinutes(61), $id);
        $this->assertSame('queued', $this->describeAndWork());
        $requests = $sb->requests();
        $this->assertCount(1, $requests, 'B asks once');
        $this->assertSame('model-b', $requests[0]['model'], 'with B\'s chosen model');
        $this->assertStringContainsString('as it lives on B', self::requestText($requests[0]), 'about the material on B');
        $this->assertCount(1, $sa->requests(), 'A\'s server is not asked');

        $shown = $this->shownProject($id);
        $this->assertSame('Described on B.', $shown['description']['text']);
        $this->assertSame('model-b', $shown['description']['model']);
        $this->assertFalse($shown['summary_pending']);
    }

    #[Test]
    public function moved_to_a_node_with_no_model_chosen_it_is_pending_there_with_no_model(): void
    {
        [$sa] = $this->chosenStandIn([ModelStandIn::ok('First description.')]);
        [$id] = $this->describedProject('finch');

        $dirB = $this->projectDir('finch-on-b', "The finch tool, as it lives on B.\n");
        Carbon::setTestNow($this->t0->copy()->addHours(25));
        $this->moveTo(self::NODE_B, $id, $dirB);

        $this->asNode(self::NODE_B);
        $shown = $this->shownProject($id);
        $this->assertTrue($shown['summary_pending'], 'pending on B');
        $this->assertSame(
            ['code' => 'no_model', 'message' => self::reasonSentences()['no_model']],
            $shown['summary_pending_reason']
        );
        $this->assertSame('no_model', $this->describeAndWork());
        $this->assertCount(1, $sa->requests(), 'nothing is asked anywhere');
        $this->assertSame('First description.', $shown['description']['text'], 'the description is kept');
    }

    #[Test]
    public function repointed_to_another_directory_on_the_same_node_it_is_described_only_when_the_material_differs(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('Second description.')]);
        [$id] = $this->describedProject('finch');

        // Same README and manifest elsewhere on this node: nothing to do.
        $same = $this->projectDir('finch-copy', "The finch tool.\n");
        Carbon::setTestNow($this->t0->copy()->addHours(25));
        $this->moveTo(self::NODE_A, $id, $same);
        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(1, $s->requests());
        $this->assertFalse($this->shownProject($id)['summary_pending']);

        // A different README: described again.
        $other = $this->projectDir('finch-new', "The finch tool, second edition.\n");
        $this->moveTo(self::NODE_A, $id, $other);
        $this->assertTrue($this->shownProject($id)['summary_pending']);
        $this->assertSame('queued', $this->describeAndWork());
        $requests = $s->requests();
        $this->assertCount(2, $requests);
        $this->assertStringContainsString('second edition', self::requestText($requests[1]));
        $this->assertSame('Second description.', $this->shownProject($id)['description']['text']);
    }

    // ---- during a request ---------------------------------------------

    #[Test]
    public function a_project_removed_during_a_request_has_its_answer_discarded_and_nothing_published_after_the_deletion(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('Too late.')]);
        $id = $this->checkedProject('finch', "The finch tool.\n");
        $bridge = $this->enableRecordingBridge();

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, &$status): void {
            $status = $this->actingAs($this->owner)->deleteJson($this->api('/projects/'.$id))->status();
        });

        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(204, $status, 'premise: removed over HTTP during the request');
        $this->assertCount(1, $s->requests(), 'premise: the request was sent');

        $record = $this->projectRow($id);
        $this->assertNotNull($record['deleted_at'], 'the record stays removed');
        $this->assertNull($record['description'], 'the answer is not stored');
        $this->assertNull($record['description_at']);
        $this->assertNull($this->locationRow($id, allowEmpty: true), 'no location row comes back');
        $this->assertNull($this->lane()['attempt_id'], 'the lane is released');

        $items = $this->portfolioItems($bridge);
        $deletion = null;
        foreach ($items as $i => $item) {
            if (($item['tableData']['id'] ?? null) === $id && ($item['tableData']['deleted_at'] ?? null) !== null) {
                $deletion = $i;
            }
        }
        $this->assertNotNull($deletion, 'premise: the removal was published');
        $this->assertSame([], array_slice($items, $deletion + 1), 'nothing is published after the deletion');
        $this->assertStringNotContainsString('Too late.', $bridge->allPayloadText());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_project_moved_to_another_node_during_a_request_keeps_its_description(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('Written on the old node.')]);
        [$id, $dir] = $this->describedProject('finch');
        $this->changedAndChecked($id, $dir);
        $dirB = $this->projectDir('finch-on-b', "The finch tool, as it lives on B.\n");

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, $dirB, &$status): void {
            $this->asNode(self::NODE_B);
            $status = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $dirB])->status();
            $this->asNode(self::NODE_A);
        });

        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(202, $status, 'premise: moved to B during the request');
        $this->assertCount(2, $s->requests(), 'premise: the request was sent');

        $record = $this->projectRow($id);
        $this->assertSame(self::NODE_B, $record['node_id'], 'the record names B');
        $this->assertSame('First description.', $record['description'], 'the old node\'s answer is discarded');
        $this->assertSame('model-one', $record['description_model']);
        $this->assertTrue($this->t0->equalTo(Carbon::parse($record['description_at'])), 'the description time is unchanged');
        $this->assertNull($this->locationRow($id)['describe_attempt_id'], 'A\'s attempt is released');
        $this->assertNull($this->lane()['attempt_id']);
    }

    #[Test]
    public function a_project_repointed_during_a_request_keeps_its_description(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('About the old directory.')]);
        [$id, $dir] = $this->describedProject('finch');
        $this->changedAndChecked($id, $dir);
        $other = $this->projectDir('finch-elsewhere', "The finch tool, elsewhere.\n");

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, $other, &$status): void {
            $status = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $other])->status();
        });

        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(202, $status, 'premise: repointed during the request');

        $record = $this->projectRow($id);
        $this->assertSame('First description.', $record['description'], 'the answer about the old directory is discarded');
        $this->assertSame($other, $this->locationRow($id)['path'], 'premise: the location now points at the other directory');
    }

    #[Test]
    public function a_project_paused_during_a_request_keeps_its_description(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('Written while paused.')]);
        [$id, $dir] = $this->describedProject('finch');
        $this->changedAndChecked($id, $dir);

        $status = null;
        $during = $this->duringTheRequest(function () use ($id, &$status): void {
            $status = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/pause'))->status();
        });

        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(200, $status, 'premise: paused during the request');
        $this->assertCount(2, $s->requests(), 'premise: the request was sent');

        $record = $this->projectRow($id);
        $this->assertTrue((bool) $record['paused']);
        $this->assertSame('First description.', $record['description'], 'the answer is not stored');
        $this->assertTrue($this->t0->equalTo(Carbon::parse($record['description_at'])));
        $this->assertNull($this->locationRow($id)['describe_attempt_id'], 'the attempt is released');
        $this->assertFalse($this->shownProject($id)['summary_pending']);
    }

    #[Test]
    public function a_project_marked_missing_by_a_scan_during_a_request_keeps_its_description(): void
    {
        [$s] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('Written while missing.')]);
        [$id, $dir] = $this->describedProject('finch');
        $this->changedAndChecked($id, $dir);
        $changedAt = Carbon::now('UTC');

        $missing = null;
        $during = $this->duringTheRequest(function () use ($id, $dir, $changedAt, &$missing): void {
            rename($dir, $dir.'-gone');
            Carbon::setTestNow($changedAt->copy()->addMinutes(16));
            $this->runScan();
            $missing = (bool) DB::table('project_portfolio_projects')->where('id', $id)->value('missing');
        });

        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertTrue($missing, 'premise: the scan marked it missing during the request');
        $this->assertCount(2, $s->requests(), 'premise: the request was sent');

        $record = $this->projectRow($id);
        $this->assertSame('First description.', $record['description'], 'the answer is not stored');
        $this->assertTrue($this->t0->equalTo(Carbon::parse($record['description_at'])));
        $this->assertNull($this->locationRow($id)['describe_attempt_id'], 'the attempt is released');
        $this->assertFalse($this->shownProject($id)['summary_pending']);
    }

    #[Test]
    public function a_newer_description_written_by_another_holder_during_a_request_is_never_replaced(): void
    {
        // Each node has its own server and model; both are registered before
        // the recording bridge is on (llm-client's servers are bridged too).
        $sa = $this->standIn();
        $serverA = $sa->register('SA', ['model-one']);
        $sa->answer(ModelStandIn::ok('Written on A.'));
        $sb = $this->standIn();
        $serverB = $sb->register('SB', ['model-b']);
        $sb->answer(ModelStandIn::ok('Written on B.'));
        $this->chooseModel($serverA, 'model-one');
        $this->asNode(self::NODE_B);
        $this->chooseModel($serverB, 'model-b');
        $bridge = $this->enableRecordingBridge();

        // Added on B, then moved to A: A holds it with the higher claim.
        $dirB = $this->projectDir('finch-on-b', "The finch tool, on B.\n");
        $id = $this->addAndCheck($dirB, $this->owner);
        $staleFromB = $this->lastItemNaming($bridge, $id, self::NODE_B);
        $dirA = $this->projectDir('finch-on-a', "The finch tool, on A.\n");
        $this->moveTo(self::NODE_A, $id, $dirA);

        // B's older item arrives late on A's copy: the record names B again,
        // and both nodes' rows hold the project (B by the record, A by its
        // stronger claim not yet reasserted).
        (new ReplicatesRows($this, $bridge))->applyRaw($staleFromB);
        $this->asNode(self::NODE_A);
        $this->assertTrue($this->shownProject($id)['held_here'], 'premise: A holds it');
        $this->assertTrue($this->shownProject($id)['summary_pending'], 'premise: pending on A');
        $this->asNode(self::NODE_B);
        $this->assertTrue($this->shownProject($id)['held_here'], 'premise: B holds it');
        $this->assertTrue($this->shownProject($id)['summary_pending'], 'premise: pending on B');

        // While A's request is out, B describes it.
        $bOutcome = null;
        $during = $this->duringTheRequest(function () use (&$bOutcome): void {
            $this->asNode(self::NODE_B);
            $bOutcome = $this->describe();
            $this->workQueueOnce();
            $this->asNode(self::NODE_A);
        });

        $this->asNode(self::NODE_A);
        $this->assertSame('queued', $this->describe());
        $this->workQueueOnce();
        $this->assertRanDuringTheRequest($during);
        $this->assertSame('queued', $bOutcome, 'premise: B started its run during A\'s request');
        $this->assertCount(1, $sa->requests(), 'premise: A asked');
        $this->assertCount(1, $sb->requests(), 'premise: B asked');

        $record = $this->projectRow($id);
        $this->assertSame('Written on B.', $record['description'], 'A\'s older answer does not replace B\'s newer description');
        $this->assertSame('model-b', $record['description_model']);
        $described = array_values(array_filter(
            $this->portfolioItems($bridge),
            static fn (array $item): bool => ($item['tableData']['id'] ?? null) === $id && array_key_exists('description', $item['tableData']) && $item['tableData']['description'] !== null
        ));
        $this->assertCount(1, $described, 'one description is published');
        $this->assertSame('Written on B.', $described[0]['tableData']['description']);
        $this->assertNull($this->locationRow($id, self::NODE_A)['describe_attempt_id'], 'A\'s attempt is released');
    }

    #[Test]
    public function a_holder_whose_claim_the_record_has_not_caught_up_with_describes_it_and_reasserts_its_claim(): void
    {
        $sb = $this->standIn();
        $serverB = $sb->register('SB', ['model-b']);
        $sb->answer(ModelStandIn::ok('Written on B.'));
        $this->asNode(self::NODE_B);
        $this->chooseModel($serverB, 'model-b');
        $this->asNode(self::NODE_A);
        $bridge = $this->enableRecordingBridge();

        $dirA = $this->projectDir('finch', "The finch tool.\n");
        $id = $this->addAndCheck($dirA, $this->owner);
        $staleFromA = $this->lastItemNaming($bridge, $id, self::NODE_A);

        $dirB = $this->projectDir('finch-on-b', "The finch tool, on B.\n");
        $this->moveTo(self::NODE_B, $id, $dirB);
        $claimB = $this->locationRow($id, self::NODE_B);

        // A's older item arrives late: the record names A again.
        (new ReplicatesRows($this, $bridge))->applyRaw($staleFromA);
        $this->assertSame(self::NODE_A, $this->projectRow($id)['node_id'], 'premise: the record names A');

        $this->asNode(self::NODE_B);
        $this->assertTrue($this->shownProject($id)['held_here'], 'premise: B still holds it');
        $bridge->reset();
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $sb->requests());

        $record = $this->projectRow($id);
        $this->assertSame('Written on B.', $record['description']);
        $this->assertSame(self::NODE_B, $record['node_id'], 'the description\'s save carries B\'s claim');
        $this->assertSame((int) $claimB['holder_epoch'], (int) $record['holder_epoch']);
        $items = $this->portfolioItems($bridge);
        $this->assertCount(1, $items, 'one save, one publish');
        $this->assertSame(self::NODE_B, $items[0]['tableData']['node_id']);
        $this->assertSame('Written on B.', $items[0]['tableData']['description']);
    }

    #[Test]
    public function a_setting_changed_during_a_request_stores_the_answer_under_the_model_asked_and_the_next_request_uses_the_new_one(): void
    {
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('Written with one.'), ModelStandIn::ok('Written with two.')]);
        $first = $this->checkedProject('alpha', "Alpha.\n");
        Carbon::setTestNow(Carbon::now('UTC')->addSecond());
        $second = $this->checkedProject('beta', "Beta.\n");

        $status = null;
        $during = $this->duringTheRequest(function () use ($server, &$status): void {
            $status = $this->actingAs($this->makeUser())->putJson($this->api('/settings/analysis-model'), [
                'server_id' => (string) $server->id,
                'model'     => 'model-two',
            ])->status();
        });

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertRanDuringTheRequest($during);
        $this->assertSame(200, $status, 'premise: the setting was changed during the first request');

        $requests = $s->requests();
        $this->assertCount(2, $requests);
        $this->assertSame('model-one', $requests[0]['model']);
        $this->assertSame('model-two', $requests[1]['model'], 'the next claim asks the new model');
        $this->assertSame('Written with one.', $this->projectRow($first)['description']);
        $this->assertSame('model-one', $this->projectRow($first)['description_model'], 'stored under the model that was asked');
        $this->assertSame('Written with two.', $this->projectRow($second)['description']);
        $this->assertSame('model-two', $this->projectRow($second)['description_model']);
    }

    // ------------------------------------------------------------------

    /**
     * A plain project directory with a README and a manifest (plus $extra
     * files). Returns its path.
     *
     * @param array<string, string> $extra
     */
    private function projectDir(string $name, string $readme, array $extra = []): string
    {
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', $readme);
        file_put_contents($dir.'/composer.json', '{"name":"acme/finch"}');
        foreach ($extra as $file => $content) {
            file_put_contents($dir.'/'.$file, $content);
        }

        return $dir;
    }

    /** A project of the owner's on this node, added and checked. Returns its id. */
    private function checkedProject(string $name, string $readme): string
    {
        return $this->addAndCheck($this->projectDir($name, $readme), $this->owner);
    }

    /**
     * A project added, checked and described once at t0 (on node A, with
     * the stand-in already chosen). Returns [id, directory].
     *
     * @return array{0: string, 1: string}
     */
    private function describedProject(string $name): array
    {
        $dir = $this->projectDir($name, "The finch tool.\n");
        $id = $this->addAndCheck($dir, $this->owner);

        Carbon::setTestNow($this->t0);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertSame('First description.', $this->projectRow($id)['description'], 'premise: described');

        return [$id, $dir];
    }

    /** The README changed and the scan (25 h after t0) saw it: pending again. */
    private function changedAndChecked(string $id, string $dir): void
    {
        file_put_contents($dir.'/README.md', "The finch tool, rewritten.\n");
        $this->scanAt($this->t0->copy()->addHours(25), $id);
        $this->settleNoteStartingPoints();
        $this->assertTrue($this->shownProject($id)['summary_pending'], 'premise: pending after the README change');
    }

    /** A second stand-in, registered and chosen as node B's analysis model. */
    private function chosenOnB(array $texts): ModelStandIn
    {
        $sb = $this->standIn();
        $server = $sb->register('SB', ['model-b']);
        $sb->script(...array_map(static fn (string $t): array => ModelStandIn::ok($t), $texts));
        $this->asNode(self::NODE_B);
        $this->chooseModel($server, 'model-b');
        $this->asNode(self::NODE_A);

        return $sb;
    }

    /** One scan sweep on node B (the current node) at $at, which must check $id there. */
    private function scanOnB(Carbon $at, string $id): void
    {
        Carbon::setTestNow($at);
        $this->runScan();
        $this->assertTrue(
            $at->equalTo(Carbon::parse($this->locationRow($id, self::NODE_B)['last_checked_at'])),
            'premise: B\'s sweep checked it'
        );
    }

    /** POST /projects/{id}/move on $nodeId (202), and that node's check worked. */
    private function moveTo(string $nodeId, string $id, string $path): void
    {
        $this->asNode($nodeId);
        $move = $this->actingAs($this->owner)->postJson($this->api('/projects/'.$id.'/move'), ['path' => $path]);
        $move->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNotNull($this->locationRow($id, $nodeId)['last_success_at'], 'premise: the moved project was checked on '.$nodeId);
    }

    /** @return list<array> the items published to this package's streams, in order */
    private function portfolioItems(RecordingMultiChain $bridge): array
    {
        return array_values(array_map(
            static fn (array $p): array => $p['entry'] ?? [],
            array_filter($bridge->published, static fn (array $p): bool => str_starts_with($p['stream'], 'project_portfolio'))
        ));
    }

    /** The raw payload of the last published project item naming $nodeId as holder. */
    private function lastItemNaming(RecordingMultiChain $bridge, string $id, string $nodeId): string
    {
        $raw = null;
        foreach ($bridge->published as $p) {
            $data = $p['entry']['tableData'] ?? [];
            if (($p['entry']['tableName'] ?? null) === 'project_portfolio_projects'
                && ($data['id'] ?? null) === $id && ($data['node_id'] ?? null) === $nodeId) {
                $raw = $p['raw'];
            }
        }
        $this->assertNotNull($raw, "premise: an item naming {$nodeId} was published");

        return $raw;
    }
}
