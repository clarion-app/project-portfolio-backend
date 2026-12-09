<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use ClarionApp\MultiChain\Facades\MultiChain;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * The failure text a project shows for its change note comes from the
 * real failure path: a server address with credentials in it, a 500
 * whose body echoes the bearer token, the Host and 5,000 characters, a
 * closed port, a slow server, a reached spending ceiling, a save whose
 * publish throws. What is stored in `note_reason` and what the API shows
 * is the fixed sentence for that failure, at most 255 characters, with no
 * token, no credentials, no address and no body text. A server failure
 * ends the run (no second request) and backs the node off; a ceiling
 * stops only its owner's notes and is not counted.
 */
class FailureTextTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const MODEL = 'model-one';

    private const SPENDING = 'A spending limit has been reached, so the request was not sent.';

    private const SAVE_FAILED = 'The change note could not be saved.';

    private GitRepoBuilder $builder;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        $this->start = Carbon::parse('2026-12-10 09:00:00', 'UTC');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        try {
            $this->stopStandIns();
        } finally {
            Carbon::setTestNow();
            $this->builder->cleanup();
            parent::tearDown();
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function serverFailures(): array
    {
        return [
            'credentials in the address' => ['credentials', 'The model server refused or failed the request (HTTP 500).'],
            'HTTP 500 echoing secrets'   => ['server_error', 'The model server refused or failed the request (HTTP 500).'],
            'unreachable'                => ['unreachable', 'The model server could not be reached.'],
            'timed out'                  => ['timed_out', 'The model server did not answer in time.'],
        ];
    }

    #[Test]
    #[DataProvider('serverFailures')]
    public function a_server_failure_is_shown_in_its_fixed_sentence_and_ends_the_run(string $failure, string $sentence): void
    {
        $owner = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')], self::MODEL, [self::MODEL]);
        $first = $this->builder->repo('first');
        $second = $this->builder->repo('second');
        $ids = [$this->addAndCheck($first, $owner)];
        Carbon::setTestNow($this->start->copy()->addSecond());
        $ids[] = $this->addAndCheck($second, $owner);
        $this->describedFirst($ids[0], $s);
        $this->assertNotNull($this->projectRow($ids[1])['description'], 'premise: both are described');

        match ($failure) {
            'credentials' => $server->update(['server_url' => $s->credentialedUrl()]),
            'unreachable' => $server->update(['server_url' => ModelStandIn::closedPortUrl()]),
            default       => null,
        };
        $s->answer($failure === 'timed_out'
            ? ModelStandIn::delay(3)
            : ModelStandIn::status(500, 'rejected key {authorization} at host {host} user:secret '.str_repeat('body-text ', 500)));
        if ($failure === 'timed_out') {
            config(['llm-client.providers.openai.timeout' => 1]);
        }
        $this->builder->commit($first, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->builder->commit($second, 'Add the lexer', ['lexer.php' => "<?php\n"]);
        $this->scanAt(null, ...$ids);

        $this->assertSame('queued', $this->describeAndWork(), 'the changes start a run');
        $this->assertNoFailedJobs();

        $failed = array_values(array_filter($ids, fn (string $id): bool => $this->locationRow($id)['note_failed_at'] !== null));
        $this->assertCount(1, $failed, 'one note attempt failed');
        $failedId = $failed[0];
        $otherId = $failedId === $ids[0] ? $ids[1] : $ids[0];

        $stored = (string) $this->locationRow($failedId)['note_reason'];
        $this->assertSame($sentence, $stored, 'the stored reason is the fixed sentence');
        $shown = $this->shownProject($failedId)['summary_pending_reason'];
        $this->assertSame(['code' => 'last_failed', 'message' => $sentence], $shown, 'the API shows the same sentence');
        foreach ([$stored, (string) $shown['message']] as $text) {
            $this->assertSecretFree($text, $s, $server);
            $this->assertStringNotContainsString('body-text', $text);
        }

        // The run ended on the failure: the other project was never tried.
        $lane = $this->lane();
        $this->assertSame('server_failed', $lane['run_end_reason']);
        $this->assertSame(Carbon::now('UTC')->addMinutes(15)->toDateTimeString(), Carbon::parse($lane['backoff_until'])->toDateTimeString(), 'the node backs off');
        $this->assertNull($this->locationRow($otherId)['note_attempted_at'], 'no second attempt in the run');
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'one request, counted');
        $this->assertCount($failure === 'unreachable' ? 0 : 1, self::noteRequests($s), 'no second request in the run');
        $this->assertSame([], $this->notesOf($failedId, allowEmpty: true));
    }

    #[Test]
    public function a_save_that_throws_is_shown_in_its_fixed_sentence(): void
    {
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), ModelStandIn::ok('Never stored.')], self::MODEL, [self::MODEL]);
        $dir = $this->builder->repo('unsaved');
        $id = $this->addAndCheck($dir);
        $this->describedFirst($id, $s);
        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);

        $this->enableRecordingBridge();
        $failing = $this->failingBridge('the chain at '.$s->hostPort().' refused user:secret with '.ModelStandIn::TOKEN);

        $this->assertSame('queued', $this->describeAndWork(), 'the change starts a run');
        $this->assertNoFailedJobs();
        $this->oneNoteRequest($s);
        $this->assertGreaterThan(0, $failing->attempts, 'premise: the save tried to publish');

        $stored = (string) $this->locationRow($id)['note_reason'];
        $this->assertSame(self::SAVE_FAILED, $stored, 'the stored reason is the fixed sentence');
        $shown = $this->shownProject($id)['summary_pending_reason'];
        $this->assertSame(['code' => 'last_failed', 'message' => self::SAVE_FAILED], $shown, 'the API shows the same sentence');
        foreach ([$stored, (string) $shown['message']] as $text) {
            $this->assertSecretFree($text, $s, $server);
            $this->assertStringNotContainsString('chain', $text, "nothing of the exception's message");
        }
        $this->assertSame('save_failed', $this->lane()['run_end_reason']);
    }

    #[Test]
    public function a_reached_ceiling_stops_only_its_owners_notes_and_is_not_counted(): void
    {
        $ownerA = $this->makeUser();
        $ownerB = $this->makeUser();
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')], self::MODEL, [self::MODEL]);
        $dirA = $this->builder->repo('owner-a');
        $dirB = $this->builder->repo('owner-b');
        $projectA = $this->addAndCheck($dirA, $ownerA);
        Carbon::setTestNow($this->start->copy()->addSecond());
        $projectB = $this->addAndCheck($dirB, $ownerB);
        $this->describedFirst($projectA, $s);
        $this->assertNotNull($this->projectRow($projectB)['description'], 'premise: both are described');

        // A spends past a stop-mode ceiling with one real Test (one input
        // token costs 0.10, the answer counts 120 prompt tokens: 12.00).
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::MODEL,
            ['reused_input_rate' => '0.00000000', 'fresh_input_rate' => '100000.00000000', 'output_rate' => '0.00000000'],
            Carbon::now()->subHour(),
        );
        $this->spendAs($ownerA, $server);
        $this->app->make(SpendingCeilingService::class)->upsert(BudgetScope::User, (string) $ownerA->id, [
            'amount'           => '5.00',
            'period_type'      => 'day',
            'enforcement_mode' => 'stop',
        ]);
        $s->answer(ModelStandIn::ok('Noted for B.'));

        $this->builder->commit($dirA, 'Change for A', ['a.php' => "<?php\n"]);
        $this->builder->commit($dirB, 'Change for B', ['b.php' => "<?php\n"]);
        $this->scanAt(null, $projectA, $projectB);

        $this->assertSame('queued', $this->describeAndWork(), 'one run');
        $this->assertNoFailedJobs();

        $this->assertSame(self::SPENDING, $this->locationRow($projectA)['note_reason']);
        $shownA = $this->shownProject($projectA, $ownerA);
        $this->assertNull($shownA['latest_change_note']);
        $this->assertSame(['code' => 'last_failed', 'message' => self::SPENDING], $shownA['summary_pending_reason']);
        $this->assertSecretFree(self::SPENDING, $s, $server);

        $this->assertSame('Noted for B.', $this->shownProject($projectB, $ownerB)['latest_change_note']['text'] ?? null, "B's note is written in the same run");
        $this->assertCount(1, self::noteRequests($s), "only B's note request was sent");
        $this->assertSame(
            [$projectB],
            DB::table('project_portfolio_description_requests')->where('work', 'note')->pluck('project_id')->map(fn ($id) => (string) $id)->all(),
            'the refused request is not counted'
        );
    }

    // ------------------------------------------------------------------

    /** One answered Test as $user, so $user has spent. */
    private function spendAs(User $user, Server $server): void
    {
        $before = DB::table('usage_records')->where('user_id', (string) $user->id)->count();
        $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => self::MODEL,
        ])->assertStatus(202);
        $this->workQueueOnce();

        $response = $this->actingAs($user)->getJson($this->api('/settings/analysis-model/test'));
        $this->assertSame('succeeded', $response->json('state'), 'premise: the test spent');
        $this->assertSame($before + 1, DB::table('usage_records')->where('user_id', (string) $user->id)->count(), 'premise: A has usage');
    }

    /**
     * Replace the recording bridge with one whose publish to the
     * change-note stream throws $message, as an unreachable chain would.
     */
    private function failingBridge(string $message): RecordingMultiChain
    {
        $failing = new class ($message) extends RecordingMultiChain {
            public int $attempts = 0;

            public function __construct(private string $failure)
            {
            }

            public function publish($stream, $key, $value)
            {
                if ($stream === 'project_portfolio_change_notes') {
                    $this->attempts++;
                    throw new RuntimeException($this->failure);
                }

                return parent::publish($stream, $key, $value);
            }
        };
        $this->app->singleton('multichain', fn () => $failing);
        MultiChain::clearResolvedInstance('multichain');

        return $failing;
    }
}
