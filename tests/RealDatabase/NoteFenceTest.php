<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use ClarionApp\ProjectPortfolio\Notes\NoteListingCodec;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\RecordingMultiChain;

/**
 * The change-note fence and lock order on MariaDB, with each note job in
 * a forked worker whose request the stand-in holds on a FIFO while the
 * parent arranges the race. The parent holds a row lock until every
 * contender waits for it (seen in `information_schema.PROCESSLIST`), so
 * the collision is certain rather than a matter of timing:
 *
 * - two nodes whose rows both hold one project (one by the record, one by
 *   a stronger claim the record has not caught up with) both owe a note,
 *   both claim and ask; both answers are released while the parent holds
 *   the project row: exactly one note is stored and published, and the
 *   other answer is set aside without a failure mark;
 * - a forked scan and a note writer on the same plain project, the scan
 *   waiting for the location row first: no deadlock, both write, and the
 *   stored listing matches the starting point;
 * - a move over HTTP to another directory and a note writer, or a
 *   description writer, on the same project, in each order of arrival:
 *   all three take the location row before the project row, so the move
 *   is never a deadlock victim (never a 500); the writer that asked first
 *   stores its answer exactly once, and the one that asks after the move
 *   sets it aside quietly.
 *
 * Each forked worker publishes to a file and logs to a file (its copies
 * of the bridge and the log are its own), so the parent can read both.
 */
#[Group('real-db')]
class NoteFenceTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;

    private const NOTES_STREAM = 'project_portfolio_change_notes';

    private const SAVE_FAILED = 'The change note could not be saved.';

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        self::useTheDatabaseQueue($app);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->skippedClass) {
            $this->setUpDescribing();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownDescribing();
        parent::tearDown();
    }

    #[Test]
    public function two_nodes_noting_at_once_store_one_note_and_set_the_other_answer_aside(): void
    {
        $this->assertReady();
        $this->requireForks();

        $owner = $this->makeRealUser();
        $t0 = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($t0);
        $sa = $this->chosenOn(self::NODE_A, $owner, 'SA', 'model-one', [ModelStandIn::ok('Described on A.')]);
        $sb = $this->chosenOn(self::NODE_B, $owner, 'SB', 'model-b', [ModelStandIn::ok('Described on B.')]);

        // Described on A at t0.
        [$id, $dirA] = $this->checkedProject($owner, 'finch');
        $this->assertSame('queued', self::sweep());
        $this->workEachNodesJobs();
        $this->assertSame('Described on A.', DB::table('project_portfolio_projects')->where('id', $id)->value('description'), 'premise: described on A');
        $claimA = (int) DB::table('project_portfolio_projects')->where('id', $id)->value('holder_epoch');

        // A day later it is moved to B (a copy of the directory); B's first
        // check sets its starting point, and any description B owes is
        // written before the notes begin.
        $moved = $t0->copy()->addHours(25);
        Carbon::setTestNow($moved);
        $dirB = $this->copyOf($dirA, 'finch-on-b');
        $this->asNode(self::NODE_B);
        $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $dirB])->assertStatus(202);
        $this->workTheQueueOnce();
        Carbon::setTestNow($moved->copy()->addMinute());
        if (self::sweep() === 'queued') {
            $this->workEachNodesJobs();
        }

        // B's directory changes and B's scan sees it.
        file_put_contents($dirB.'/docs/on-b.txt', "Changed on B.\n");
        Carbon::setTestNow($moved->copy()->addMinutes(16));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        $this->asNode(self::NODE_A);

        // A's older claim arrives late: the record names A again. A holds
        // the project by the record, B by its stronger claim.
        $this->applyPayload([
            'id'           => $id,
            'node_id'      => self::NODE_A,
            'location_key' => LocationKey::for(self::NODE_A, (string) $this->locationOn(self::NODE_A, $id)->path),
            'holder_epoch' => $claimA,
        ]);

        // A's directory changes too, and A's scan sees it.
        file_put_contents($dirA.'/docs/on-a.txt', "Changed on A.\n");
        Carbon::setTestNow($moved->copy()->addMinutes(32));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        $bases = [];
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $row = $this->locationOn($node, $id);
            $this->assertNotNull($row->note_owed_since, "premise: {$node} owes a note");
            $bases[$node] = $row->note_base_fingerprint;
        }
        $this->assertSame([], DB::table('project_portfolio_change_notes')->where('project_id', $id)->pluck('id')->all(), 'premise: no note yet');

        // An hour after B's first check, both nodes ask at once, each from
        // its own lane; each node's job is queued only once the other
        // node's worker is in its request.
        Carbon::setTestNow($moved->copy()->addMinutes(62));
        $sa->script(ModelStandIn::blocked());
        $sb->script(ModelStandIn::blocked());
        $saBefore = count($sa->requests());
        $sbBefore = count($sb->requests());
        $dir = $this->tempDir('note-fence-two-nodes');
        $pids = [];
        $holding = false;
        try {
            $this->assertSame('queued', self::sweep(), 'A starts a run');
            $this->assertSame(1, DB::table('jobs')->count(), 'premise: only A\'s job is queued');
            $pids['worker-a'] = $this->forkWorker($dir, 'worker-a', self::NODE_A);
            $this->waitForRequest($sa, $saBefore + 1, $dir, 'worker-a');

            $this->asNode(self::NODE_B);
            $this->assertSame('queued', self::sweep(), 'B starts a run of its own');
            $this->assertSame(1, DB::table('jobs')->whereNull('reserved_at')->count(), 'premise: only B\'s job is waiting');
            $this->asNode(self::NODE_A);
            $pids['worker-b'] = $this->forkWorker($dir, 'worker-b', self::NODE_B);
            $this->waitForRequest($sb, $sbBefore + 1, $dir, 'worker-b');
            foreach ([self::NODE_A, self::NODE_B] as $node) {
                $this->assertNotNull($this->locationOn($node, $id)->note_attempt_id, "premise: {$node} is asking for a note");
            }

            // Both answers are let go while the parent holds the project
            // row, so both writers reach it before either has written.
            DB::beginTransaction();
            $holding = true;
            DB::table('project_portfolio_projects')->where('id', $id)->lockForUpdate()->first();
            $sa->release('Written on A.');
            $sb->release('Written on B.');
            $this->waitForRowWaiters('project_portfolio_projects', 2);
            DB::commit();
            $holding = false;
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker-a', 'worker-b']);
            $published = array_merge($this->notePublishes($dir, 'worker-a'), $this->notePublishes($dir, 'worker-b'));
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get();
        $this->assertCount(1, $notes, 'exactly one note within the hour');
        $this->assertContains($notes[0]->text, ['Written on A.', 'Written on B.'], 'one of the answers is stored');
        $this->assertCount(1, $published, 'exactly one note is published');
        $this->assertSame($notes[0]->id, $published[0]['tableData']['id'] ?? null, 'the published note is the stored one');
        $winner = $notes[0]->text === 'Written on A.' ? self::NODE_A : self::NODE_B;
        $loser = $winner === self::NODE_A ? self::NODE_B : self::NODE_A;
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $row = $this->locationOn($node, $id);
            $this->assertNull($row->note_attempt_id, "{$node}'s attempt is released");
            $this->assertNull($row->note_reason, "{$node}: no failure is recorded");
            $this->assertNull($row->note_failed_at);
        }
        $this->assertSame($this->locationOn($winner, $id)->note_seen_fingerprint, $this->locationOn($winner, $id)->note_base_fingerprint, 'the winner\'s starting point moved to what it read');
        $this->assertSame($bases[$loser], $this->locationOn($loser, $id)->note_base_fingerprint, 'the set-aside answer leaves its node\'s starting point');
        $this->assertNotNull($this->locationOn($loser, $id)->note_owed_since, 'its change is still owed');

        // Each run's next link finds nothing; neither node notes again within the hour.
        $this->workEachNodesJobs();
        Carbon::setTestNow($moved->copy()->addMinutes(63));
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $this->asNode($node);
            $this->assertSame('nothing', self::sweep(), "{$node} has no note to write within the hour");
        }
        $this->asNode(self::NODE_A);
        $this->assertCount(1, DB::table('project_portfolio_change_notes')->where('project_id', $id)->get());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_scan_and_a_note_writer_on_the_same_plain_project_both_write_and_the_listing_matches_the_starting_point(): void
    {
        $this->assertReady();
        $this->requireForks();

        $owner = $this->makeRealUser();
        $t0 = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($t0);
        $s = $this->chosenOn(self::NODE_A, $owner, 'S', 'model-one', [ModelStandIn::ok('Described.'), ModelStandIn::blocked()]);
        [$id, $dirP] = $this->checkedProject($owner, 'wren');
        $this->assertSame('queued', self::sweep());
        $this->workEachNodesJobs();

        file_put_contents($dirP.'/docs/first.txt', "First change.\n");
        Carbon::setTestNow($t0->copy()->addMinutes(16));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        $this->assertNotNull($this->locationOn(self::NODE_A, $id)->note_owed_since, 'premise: a note is owed');

        Carbon::setTestNow($t0->copy()->addMinutes(17));
        $this->assertSame('queued', self::sweep());
        $dir = $this->tempDir('note-fence-scan');
        $pids = [];
        $holding = false;
        try {
            $pids['worker'] = $this->forkWorker($dir, 'worker', self::NODE_A);
            $this->waitForRequest($s, 2, $dir, 'worker');

            // A second change, for a scan that runs while the note is recorded.
            file_put_contents($dirP.'/docs/second.txt', "Second change.\n");
            Carbon::setTestNow($t0->copy()->addMinutes(33));

            // The scan waits for the location row first, then the note writer.
            DB::beginTransaction();
            $holding = true;
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->lockForUpdate()->first();
            $pids['scanner'] = $this->forkChild($dir, 'scanner', static function () use ($dir): int {
                self::captureLog("{$dir}/scanner.log");

                return Artisan::call('project-portfolio:scan');
            });
            $this->waitForRowWaiters('project_portfolio_locations', 1);
            $s->release('Noted.');
            $this->waitForRowWaiters('project_portfolio_locations', 2);
            DB::commit();
            $holding = false;
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker', 'scanner']);
            $this->assertSame(0, $this->childResult($dir, 'scanner')['value'], 'the scan finished');
            $logged = array_merge(self::readLines("{$dir}/worker.log"), self::readLines("{$dir}/scanner.log"));
            $published = $this->notePublishes($dir, 'worker');
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        $this->assertSame([], $logged, 'no write failed or was retried');
        $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get();
        $this->assertCount(1, $notes, 'the note is written');
        $this->assertSame('Noted.', $notes[0]->text);
        $this->assertCount(1, $published, 'and published once');
        $row = $this->locationOn(self::NODE_A, $id);
        $this->assertSame($t0->copy()->addMinutes(33)->toDateTimeString(), Carbon::parse($row->last_checked_at)->toDateTimeString(), 'the scan\'s write is committed');
        $this->assertNull($row->note_reason, 'no failure is recorded');
        $this->assertNull($row->note_attempt_id);
        $this->assertNotSame('save_failed', $this->laneRow()['run_end_reason']);

        // The listing is the starting point: the state the note was read from.
        $listing = DB::table('project_portfolio_note_listings')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
        $this->assertNotNull($listing, 'the starting listing is stored');
        $this->assertSame($row->note_base_fingerprint, $listing->fingerprint, 'the listing is the starting point\'s');
        $entries = NoteListingCodec::decode((string) $listing->entries);
        $this->assertSame((int) $listing->entry_count, count($entries));
        $this->assertSame($listing->fingerprint, NoteFingerprint::plain($entries), 'the listing decodes to the entries of that fingerprint');
        $paths = array_column($entries, 'path');
        $this->assertContains('docs/first.txt', $paths, 'the note covers the first change');
        $this->assertNotContains('docs/second.txt', $paths, 'and not the change made after it was read');

        // The second change is not lost: the next check finds it owed.
        Carbon::setTestNow($t0->copy()->addMinutes(49));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        $row = $this->locationOn(self::NODE_A, $id);
        $this->assertNotSame($row->note_base_fingerprint, $row->note_seen_fingerprint, 'the second change is seen');
        $this->assertNotNull($row->note_owed_since, 'and owed');
        $this->workEachNodesJobs();
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_move_asking_first_and_a_note_writer_never_deadlock_and_the_answer_is_set_aside(): void
    {
        $this->assertSetAside($this->moveRacingAWriter('note', 'move'), 'note');
    }

    #[Test]
    public function a_move_back_to_a_node_whose_row_was_cleaned_up_during_a_note_request_never_deadlocks(): void
    {
        $this->assertSetAside($this->moveRacingAWriter('note', 'move-back'), 'note');
    }

    #[Test]
    public function a_note_writer_asking_first_and_a_move_never_deadlock_and_the_note_is_stored_once(): void
    {
        $race = $this->moveRacingAWriter('note', 'writer');

        $this->assertMoveApplied($race);
        $this->assertCount(1, $race['notes'], 'the note is stored exactly once, before the move');
        $this->assertSame('Noted.', $race['notes'][0]->text, 'whole');
        $this->assertCount(1, $race['published'], 'and published once');
        $this->assertSame($race['notes'][0]->id, $race['published'][0]['tableData']['id'] ?? null, 'the published note is the stored one');
        $this->assertSame([], $race['workerLog'], 'no write failed');
        $this->assertNotSame('save_failed', $race['lane']['run_end_reason']);
        $row = $this->locationOn(self::NODE_A, $race['id']);
        $this->assertNull($row->note_base_fingerprint, 'the moved row starts with no starting point (no note for the move)');
        $this->assertNull($row->note_reason);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_move_asking_first_and_a_description_writer_never_deadlock_and_the_answer_is_set_aside(): void
    {
        $this->assertSetAside($this->moveRacingAWriter('description', 'move'), 'description');
    }

    #[Test]
    public function a_move_back_to_a_node_whose_row_was_cleaned_up_during_a_description_request_never_deadlocks(): void
    {
        $this->assertSetAside($this->moveRacingAWriter('description', 'move-back'), 'description');
    }

    #[Test]
    public function a_description_writer_asking_first_and_a_move_never_deadlock_and_the_description_is_stored_once(): void
    {
        $race = $this->moveRacingAWriter('description', 'writer');

        $this->assertMoveApplied($race);
        $this->assertSame('Described.', $race['record']->description, 'the description is stored whole, before the move');
        $this->assertNotNull($race['record']->description_at);
        $described = array_values(array_filter(
            $race['published'],
            static fn (array $item): bool => ($item['tableData']['description'] ?? null) === 'Described.',
        ));
        $this->assertCount(1, $described, 'and published once by the writer');
        $this->assertSame([], $race['workerLog'], 'no write failed');
        $this->assertNotSame('save_failed', $race['lane']['run_end_reason']);
        $this->assertNull($this->locationOn(self::NODE_A, $race['id'])->describe_reason);
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /**
     * A move over HTTP to another directory on this node and a $kind
     * writer ('note' or 'description') on the same project at once. The
     * writer's request is held by the stand-in; the parent holds the
     * project row while the one named by $first ('move' or 'writer') asks
     * for its rows, then the other, and lets go once both wait. Both
     * orders of arrival are certain collisions: before the move took its
     * rows in the writers' order, the move asking first deadlocked.
     *
     * 'move-back': during the request the project is moved to node B and
     * A's scan drops A's superseded row; then it is moved back to A
     * (asking first, with no row of its own to lock) while A's writer
     * records. A writer that finds its row gone must not wait for the
     * project row while holding the gap the move inserts A's new row
     * into: the parent lets go once the writer waits or has finished.
     *
     * @return array{move: array, id: string, target: string, record: object, notes: list<object>, published: list<array>, workerLog: list<string>, moverLog: string, lane: array}
     */
    private function moveRacingAWriter(string $kind, string $first): array
    {
        $this->assertReady();
        $this->requireForks();

        $owner = $this->makeRealUser();
        $t0 = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($t0);
        if ($kind === 'note') {
            $s = $this->chosenOn(self::NODE_A, $owner, 'S', 'model-one', [ModelStandIn::ok('Described.'), ModelStandIn::blocked()]);
            [$id, $dirP] = $this->checkedProject($owner, 'heron');
            $this->assertSame('queued', self::sweep());
            $this->workEachNodesJobs();

            file_put_contents($dirP.'/docs/change.txt', "A change.\n");
            Carbon::setTestNow($t0->copy()->addMinutes(16));
            $this->assertSame(0, Artisan::call('project-portfolio:scan'));
            $this->assertNotNull($this->locationOn(self::NODE_A, $id)->note_owed_since, 'premise: a note is owed');
            $answer = 'Noted.';
            $requests = 2;
        } else {
            $s = $this->chosenOn(self::NODE_A, $owner, 'S', 'model-one', [ModelStandIn::blocked()]);
            [$id, $dirP] = $this->checkedProject($owner, 'heron');
            $this->assertNull(DB::table('project_portfolio_projects')->where('id', $id)->value('description'), 'premise: never described');
            $answer = 'Described.';
            $requests = 1;
        }
        $target = $first === 'move-back' ? $dirP : $this->copyOf($dirP, 'heron-moved');

        Carbon::setTestNow($t0->copy()->addMinutes(17));
        $this->assertSame('queued', self::sweep());
        $dir = $this->tempDir('note-fence-move');
        $pids = [];
        $holding = false;
        $rows = ['project_portfolio_projects', 'project_portfolio_locations'];
        try {
            $pids['worker'] = $this->forkWorker($dir, 'worker', self::NODE_A);
            $this->waitForRequest($s, $requests, $dir, 'worker');
            $attempt = $kind === 'note' ? 'note_attempt_id' : 'describe_attempt_id';
            $this->assertNotNull($this->locationOn(self::NODE_A, $id)->{$attempt}, "premise: the {$kind} is being asked for");
            if ($first === 'move-back') {
                $this->asNode(self::NODE_B);
                $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $this->copyOf($dirP, 'heron-on-b')])->assertStatus(202);
                $this->asNode(self::NODE_A);
                $this->assertSame(0, Artisan::call('project-portfolio:scan'));
                $this->assertNull(
                    DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first(),
                    'premise: A\'s scan dropped A\'s superseded row during the request'
                );
            }

            DB::beginTransaction();
            $holding = true;
            DB::table('project_portfolio_projects')->where('id', $id)->lockForUpdate()->first();
            $fork = function () use ($dir, $owner, $id, $target): int {
                return $this->forkChild($dir, 'mover', function () use ($dir, $owner, $id, $target): array {
                    self::captureLog("{$dir}/mover.log");
                    $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects/'.$id.'/move', ['path' => $target]);

                    return ['status' => $response->status(), 'reason' => $response->json('reason')];
                });
            };
            if ($first === 'writer') {
                $s->release($answer);
                $this->waitForRowWaiters($rows, 1);
                $pids['mover'] = $fork();
                $this->waitForRowWaiters($rows, 2);
            } else {
                $pids['mover'] = $fork();
                $this->waitForRowWaiters($rows, 1);
                $s->release($answer);
                $this->waitForRowWaiters($rows, 2, $first === 'move-back' ? fn (): bool => $this->childResult($dir, 'worker') !== null : null);
            }
            DB::commit();
            $holding = false;
            $this->waitForChildren($pids);
            $this->assertChildrenOk($dir, ['worker', 'mover']);
            $move = $this->childResult($dir, 'mover')['value'];
            $workerLog = self::readLines("{$dir}/worker.log");
            $moverLog = implode("\n", self::readLines("{$dir}/mover.log"));
            $published = $kind === 'note' ? $this->notePublishes($dir, 'worker') : $this->projectPublishes($dir, 'worker');
        } finally {
            if ($holding) {
                DB::rollBack();
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }

        return [
            'move'      => $move,
            'id'        => $id,
            'target'    => $target,
            'record'    => DB::table('project_portfolio_projects')->where('id', $id)->first(),
            'notes'     => DB::table('project_portfolio_change_notes')->where('project_id', $id)->get()->all(),
            'published' => $published,
            'workerLog' => $workerLog,
            'moverLog'  => $moverLog,
            'lane'      => $this->laneRow(),
        ];
    }

    /** The move went through, and the writer, finding the row replaced or gone, set its answer aside quietly. */
    private function assertSetAside(array $race, string $kind): void
    {
        $this->assertMoveApplied($race);
        $this->assertSame([], $race['workerLog'], 'set aside quietly, not recorded as a failure');
        $this->assertNotSame('save_failed', $race['lane']['run_end_reason']);
        $row = $this->locationOn(self::NODE_A, $race['id']);
        if ($kind === 'note') {
            $this->assertCount(0, $race['notes'], 'the project moved during the request: the answer is set aside');
            $this->assertSame([], $race['published'], 'nothing is published');
            $this->assertNull($row->note_base_fingerprint, 'the moved row starts with no starting point (its first check sets one)');
            $this->assertNull($row->note_reason, 'no failure is recorded');
            $this->assertNull($row->note_attempt_id);
        } else {
            $this->assertNull($race['record']->description, 'the project moved during the request: the answer is set aside');
            $this->assertNull($race['record']->description_at);
            $this->assertSame([], $race['published'], 'the writer publishes nothing');
            $this->assertNull($row->describe_reason, 'no failure is recorded');
            $this->assertNull($row->describe_attempt_id);
        }
        $this->assertNoFailedJobs();
    }

    /** The move went through: never a 500, the project at the new directory, one location row, the lane released. */
    private function assertMoveApplied(array $race): void
    {
        $this->assertNotSame(500, $race['move']['status'], 'a move racing a writer never fails with a 500; the move logged: '.$race['moverLog']);
        $this->assertSame(202, $race['move']['status'], 'the move is accepted: '.json_encode($race['move']));
        $this->assertSame('', $race['moverLog'], 'the move logged nothing');
        $this->assertSame(LocationKey::for(self::NODE_A, $race['target']), $race['record']->location_key, 'the move is applied');
        $rows = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $race['id'])->get();
        $this->assertCount(1, $rows, 'one location row on this node, the moved one');
        $this->assertSame($race['target'], $rows[0]->path);
        $this->assertNull($race['lane']['attempt_id'], 'the lane is released');
    }


    private function requireForks(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }
    }

    private function asNode(string $nodeId): void
    {
        $this->app['config']->set('clarion.node_id', $nodeId);
    }

    private function locationOn(string $nodeId, string $id): object
    {
        $row = DB::table('project_portfolio_locations')->where('node_id', $nodeId)->where('project_id', $id)->first();
        $this->assertNotNull($row, "a location row on {$nodeId}");

        return $row;
    }

    /**
     * A started stand-in (one request at a time), registered as $name with
     * $model, given $answers, and saved over HTTP as $nodeId's analysis
     * model.
     */
    private function chosenOn(string $nodeId, User $as, string $name, string $model, array $answers): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->describeStandIns[] = $standIn;
        $server = $standIn->register($name, [$model]);
        $standIn->script(...$answers);

        $this->asNode($nodeId);
        $this->actingAs($as)->putJson('/api/clarion-app/project-portfolio/settings/analysis-model', [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ])->assertStatus(200);
        $this->asNode(self::NODE_A);

        return $standIn;
    }

    /**
     * A plain project with a README, a manifest and a docs/ folder, added
     * over HTTP on node A and checked through the queue. Returns [id, directory].
     *
     * @return array{0: string, 1: string}
     */
    private function checkedProject(User $owner, string $name): array
    {
        $dir = $this->describeFixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} tool.\n");
        file_put_contents($dir.'/composer.json', '{"name":"acme/'.$name.'"}');
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/index.txt', "Index.\n");

        $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $this->workTheQueueOnce();
        $id = (string) $response->json('id');
        $this->assertNotNull($this->locationOn(self::NODE_A, $id)->note_base_fingerprint, 'premise: the first check set a starting point');

        return [$id, $dir];
    }

    /** A copy of the plain directory $from (one level of folders) named $name. */
    private function copyOf(string $from, string $name): string
    {
        $to = $this->describeFixtures->plainDir($name);
        foreach (['README.md', 'composer.json'] as $file) {
            copy($from.'/'.$file, $to.'/'.$file);
        }
        mkdir($to.'/docs');
        foreach (glob($from.'/docs/*') ?: [] as $file) {
            copy($file, $to.'/docs/'.basename($file));
        }

        return $to;
    }

    /**
     * Fork a worker for $nodeId that publishes to "{$dir}/{$role}.publishes",
     * logs warnings and errors to "{$dir}/{$role}.log" and runs one
     * `queue:work --once`.
     */
    private function forkWorker(string $dir, string $role, string $nodeId): int
    {
        return $this->forkChild($dir, $role, function () use ($dir, $role, $nodeId): bool {
            $this->app['config']->set('clarion.node_id', $nodeId);
            self::captureLog("{$dir}/{$role}.log");
            $log = "{$dir}/{$role}.publishes";
            $this->app->singleton('multichain', static fn () => new class($log) extends RecordingMultiChain {
                public function __construct(private string $log)
                {
                }

                public function publish($stream, $key, $value)
                {
                    $json = @hex2bin((string) $value);
                    file_put_contents($this->log, json_encode([
                        'stream' => (string) $stream,
                        'entry'  => $json === false ? null : json_decode($json, true),
                    ])."\n", FILE_APPEND | LOCK_EX);

                    return 'child-txid';
                }
            });
            \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
            $this->app['config']->set('eloquent-multichain-bridge.disabled', false);

            self::workOnce();

            return true;
        });
    }

    /** In a child: append every warning or worse it logs, with its context, to $path. */
    private static function captureLog(string $path): void
    {
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use ($path): void {
            if (in_array($event->level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                self::logLine($path, $event->level.' '.$event->message.' '.json_encode($event->context));
            }
        });
    }

    /** @return list<array> the change-note items a worker published */
    private function notePublishes(string $dir, string $role): array
    {
        $items = [];
        foreach (self::readLines("{$dir}/{$role}.publishes") as $line) {
            $row = json_decode($line, true);
            if (($row['stream'] ?? null) === self::NOTES_STREAM) {
                $items[] = $row['entry'] ?? [];
            }
        }

        return $items;
    }

    /** @return list<array> the project items a worker published */
    private function projectPublishes(string $dir, string $role): array
    {
        $items = [];
        foreach (self::readLines("{$dir}/{$role}.publishes") as $line) {
            $row = json_decode($line, true);
            if (($row['entry']['tableName'] ?? null) === 'project_portfolio_projects') {
                $items[] = $row['entry'];
            }
        }

        return $items;
    }

    /** Wait (bounded) until $standIn has received $count requests; on time-out, say what the worker and the lanes show. */
    private function waitForRequest(ModelStandIn $standIn, int $count, string $dir, string $role): void
    {
        $deadline = microtime(true) + 30;
        while (count($standIn->requests()) < $count) {
            if (microtime(true) > $deadline) {
                $this->fail("the request did not reach the stand-in; {$role}: ".json_encode($this->childResult($dir, $role))
                    .'; lanes: '.json_encode(DB::table('project_portfolio_describe_lanes')->get())
                    .'; jobs: '.DB::table('jobs')->count());
            }
            usleep(50_000);
        }
    }

    /**
     * Wait (bounded) until $count other sessions wait in a locking
     * statement on $table (or on any one of the tables listed), or until
     * $orElse, when given, holds.
     *
     * @param string|list<string> $table
     */
    private function waitForRowWaiters(string|array $table, int $count, ?callable $orElse = null): void
    {
        $tables = (array) $table;
        $named = implode(' OR ', array_fill(0, count($tables), 'INFO LIKE ?'));
        $bindings = array_map(static fn (string $t): string => '%`'.$t.'`%', $tables);
        $deadline = microtime(true) + 20;
        while (true) {
            $waiting = (int) DB::selectOne(
                "SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND ({$named}) AND (INFO LIKE '%for update%' OR INFO LIKE 'update %' OR INFO LIKE 'delete %')",
                $bindings
            )->waiting;
            if ($waiting >= $count || ($orElse !== null && $orElse())) {
                return;
            }
            if (microtime(true) > $deadline) {
                $this->fail("timed out waiting until {$count} sessions wait for a row of ".implode(' or ', $tables).'; sessions: '
                    .json_encode(DB::select('SELECT ID, COMMAND, STATE, INFO FROM information_schema.PROCESSLIST')));
            }
            usleep(20_000);
        }
    }

    /** Work the queue in this process, each job as the node it was queued for. */
    private function workEachNodesJobs(): void
    {
        for ($i = 0; $i < 10 && DB::table('jobs')->count() > 0; $i++) {
            $payload = (string) DB::table('jobs')->orderBy('id')->value('payload');
            $this->asNode(str_contains($payload, self::NODE_B) ? self::NODE_B : self::NODE_A);
            $this->workTheQueueOnce();
        }
        $this->asNode(self::NODE_A);
        $this->assertSame(0, DB::table('jobs')->count(), 'the queue is worked');
    }

    /** Apply one project item through the real datastream:new-block. */
    private function applyPayload(array $tableData): void
    {
        $item = json_encode(['tableName' => 'project_portfolio_projects', 'tableData' => $tableData]);
        $block = ['vout' => [['items' => [['data' => bin2hex((string) $item)]]]]];
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]), 'the item applied');
    }
}
