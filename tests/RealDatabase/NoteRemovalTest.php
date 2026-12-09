<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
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
 * A project removed while its change note is being asked for, on MariaDB.
 *
 * The project already has a note. Its next note job runs in a forked
 * worker whose request the stand-in holds on a FIFO; meanwhile the parent
 * removes the project over HTTP (`DELETE /projects/{id}`, the removal path
 * that predates notes), then lets the answer go. The writer finds the
 * location row gone and sets the answer aside: no note is stored, nothing
 * is published after the deletion, no failure is recorded, and the
 * project's notes, the earlier one included, can no longer be read through
 * `GET /projects`, `GET /projects/{id}` or `GET /projects/{id}/change-notes`.
 * The next describe sweep then marks that note deleted on this node and
 * deletes the project's starting listing, logging and publishing nothing.
 *
 * The worker publishes to a file and logs to a file (its copies of the
 * bridge and the log are its own), so the parent can read both.
 */
#[Group('real-db')]
class NoteRemovalTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;

    private const NOTES_STREAM = 'project_portfolio_change_notes';

    private const API = '/api/clarion-app/project-portfolio';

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
    public function a_project_removed_during_a_note_request_gets_no_note_publishes_nothing_more_and_its_notes_are_unreadable(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $owner = $this->makeRealUser();
        $t0 = Carbon::now('UTC')->startOfSecond();
        Carbon::setTestNow($t0);
        $s = $this->chosenOn($owner, [ModelStandIn::ok('Described.'), ModelStandIn::ok('The first note.'), ModelStandIn::blocked()]);

        // Described, then a change noted: the project has one note.
        [$id, $dir] = $this->checkedProject($owner, 'heron');
        $this->assertSame('queued', self::sweep());
        $this->workAll();
        file_put_contents($dir.'/docs/first.txt', "First change.\n");
        Carbon::setTestNow($t0->copy()->addMinutes(16));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        Carbon::setTestNow($t0->copy()->addMinutes(17));
        $this->assertSame('queued', self::sweep());
        $this->workAll();
        $first = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get()->all();
        $this->assertCount(1, $first, 'premise: the project has one note');
        $this->assertSame('The first note.', $first[0]->text);
        $this->assertSame($first[0]->id, $this->read('/projects/'.$id.'/change-notes', $owner)->json('data.0.id'), 'premise: readable before the removal');

        // Two hours later another change is owed and its note asked for.
        file_put_contents($dir.'/docs/second.txt', "Second change.\n");
        Carbon::setTestNow($t0->copy()->addMinutes(120));
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        $this->assertNotNull($this->locationRow($id)->note_owed_since, 'premise: a second note is owed');
        Carbon::setTestNow($t0->copy()->addMinutes(121));
        $this->assertSame('queued', self::sweep());

        $work = $this->tempDir('note-removal');
        $pids = [];
        try {
            $pids['worker'] = $this->forkWorker($work, 'worker');
            $this->waitForRequest($s, 3, $work);
            $this->assertNotNull($this->locationRow($id)->note_attempt_id, 'premise: the note is being asked for');

            $removal = $this->actingAs($owner)->deleteJson(self::API.'/projects/'.$id);
            $this->assertSame(204, $removal->status(), 'removed over HTTP during the request: '.$removal->getContent());

            $s->release('Written after the removal.');
            $this->waitForChildren($pids);
            $this->assertChildrenOk($work, ['worker']);
            $published = self::readLines("{$work}/worker.publishes");
            $workerLog = self::readLines("{$work}/worker.log");
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($work);
        }

        $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get()->all();
        $this->assertSame([$first[0]->id], array_column($notes, 'id'), 'no note is stored after the removal');
        $this->assertSame([], $published, 'the worker publishes nothing after the deletion');
        $this->assertSame([], $workerLog, 'the answer is set aside quietly');
        $this->assertNull(
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first(),
            'no location row comes back'
        );
        $this->assertNotNull(DB::table('project_portfolio_projects')->where('id', $id)->value('deleted_at'), 'the project stays removed');
        $this->assertNull($this->laneRow()['attempt_id'], 'the lane is released');
        $this->assertNotSame('save_failed', $this->laneRow()['run_end_reason']);
        $this->assertNoFailedJobs();

        $this->assertSame(404, $this->read('/projects/'.$id.'/change-notes', $owner)->status(), 'the notes endpoint no longer answers');
        $this->assertSame(404, $this->read('/projects/'.$id, $owner)->status(), 'nor the project');
        $listed = $this->read('/projects', $owner);
        $this->assertSame(200, $listed->status());
        $this->assertNotContains($id, array_column($listed->json('data'), 'id'), 'not listed');
        $this->assertStringNotContainsString('The first note.', (string) $listed->getContent(), 'the earlier note is not shown');
        $this->assertStringNotContainsString('Written after the removal.', (string) $listed->getContent());

        // The next sweep, on the real engine, marks the removed project's
        // note deleted on this node and deletes its starting listing,
        // quietly and publishing nothing.
        $this->assertNotNull(
            DB::table('project_portfolio_note_listings')->where('node_id', self::NODE_A)->where('project_id', $id)->first(),
            'premise: the listing outlived its location row'
        );
        $bridge = new RecordingMultiChain();
        $this->app->singleton('multichain', static fn () => $bridge);
        \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
        Carbon::setTestNow($t0->copy()->addMinutes(130));
        self::sweep();
        $this->assertSame([], $logged, 'the clean-ups log nothing on MariaDB');
        $this->assertNotNull(
            DB::table('project_portfolio_change_notes')->where('id', $first[0]->id)->value('deleted_at'),
            'the sweep marks the removed project\'s note deleted'
        );
        $this->assertSame('The first note.', DB::table('project_portfolio_change_notes')->where('id', $first[0]->id)->value('text'));
        $this->assertNull(
            DB::table('project_portfolio_note_listings')->where('node_id', self::NODE_A)->where('project_id', $id)->first(),
            'the sweep deletes the listing whose location row is gone'
        );
        $this->assertSame([], $bridge->published, 'the sweep publishes nothing');
    }

    // ------------------------------------------------------------------

    private function read(string $path, User $as): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as)->getJson(self::API.$path);
    }

    private function locationRow(string $id): object
    {
        $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
        $this->assertNotNull($row, 'a location row on A');

        return $row;
    }

    /** A started stand-in, registered with model-one, given $answers and saved over HTTP as node A's analysis model. */
    private function chosenOn(User $as, array $answers): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->describeStandIns[] = $standIn;
        $server = $standIn->register('S', ['model-one']);
        $standIn->script(...$answers);
        $this->actingAs($as)->putJson(self::API.'/settings/analysis-model', [
            'server_id' => (string) $server->id,
            'model'     => 'model-one',
        ])->assertStatus(200);

        return $standIn;
    }

    /**
     * A plain project with a README and a docs/ folder, added over HTTP and
     * checked through the queue. Returns [id, directory].
     *
     * @return array{0: string, 1: string}
     */
    private function checkedProject(User $owner, string $name): array
    {
        $dir = $this->describeFixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} tool.\n");
        mkdir($dir.'/docs');
        file_put_contents($dir.'/docs/index.txt', "Index.\n");

        $response = $this->actingAs($owner)->postJson(self::API.'/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $this->workTheQueueOnce();
        $id = (string) $response->json('id');
        $this->assertNotNull($this->locationRow($id)->note_base_fingerprint, 'premise: the first check set a starting point');

        return [$id, $dir];
    }

    /** Work the queue in this process until it is empty. */
    private function workAll(): void
    {
        for ($i = 0; DB::table('jobs')->count() > 0; $i++) {
            $this->assertLessThan(20, $i, 'premise: the queue drains');
            $this->workTheQueueOnce();
        }
    }

    /**
     * Fork a worker that publishes to "{$dir}/{$role}.publishes", logs
     * warnings and worse to "{$dir}/{$role}.log" and runs one
     * `queue:work --once`.
     */
    private function forkWorker(string $dir, string $role): int
    {
        return $this->forkChild($dir, $role, function () use ($dir, $role): bool {
            Event::listen(MessageLogged::class, static function (MessageLogged $event) use ($dir, $role): void {
                if (in_array($event->level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                    self::logLine("{$dir}/{$role}.log", $event->level.' '.$event->message.' '.json_encode($event->context));
                }
            });
            $log = "{$dir}/{$role}.publishes";
            $this->app->singleton('multichain', static fn () => new class($log) extends RecordingMultiChain {
                public function __construct(private string $log)
                {
                }

                public function publish($stream, $key, $value)
                {
                    file_put_contents($this->log, (string) $stream."\n", FILE_APPEND | LOCK_EX);

                    return 'child-txid';
                }
            });
            \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
            $this->app['config']->set('eloquent-multichain-bridge.disabled', false);

            self::workOnce();

            return true;
        });
    }

    /** Wait (bounded) until $standIn has received $count requests. */
    private function waitForRequest(ModelStandIn $standIn, int $count, string $dir): void
    {
        $deadline = microtime(true) + 30;
        while (count($standIn->requests()) < $count) {
            if (microtime(true) > $deadline) {
                $this->fail('the request did not reach the stand-in; worker: '.json_encode($this->childResult($dir, 'worker'))
                    .'; jobs: '.DB::table('jobs')->count());
            }
            usleep(50_000);
        }
    }
}
