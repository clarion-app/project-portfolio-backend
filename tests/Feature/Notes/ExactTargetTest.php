<?php

namespace Tests\Feature\Notes;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\ModelPriceService;
use ClarionApp\LlmClient\Services\SpendingCeilingService;
use ClarionApp\LlmClient\ValueObjects\BudgetScope;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\TestCase;

/**
 * Only the chosen server is ever asked for a change note. A decoy server
 * D is registered and assigned to every conversation role, for the user
 * and for the installation. Through the note path, whether the model is
 * unset, the chosen server deleted, renamed, unreachable, slow, failing,
 * giving an unusable answer or refused by a spending ceiling, D's request
 * log stays empty; a renamed server is still the one asked.
 */
class ExactTargetTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;

    private const MODEL = 'model-one';

    private const SPENDING = 'A spending limit has been reached, so the request was not sent.';

    private GitRepoBuilder $builder;

    private User $owner;

    private ModelStandIn $decoy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
        $this->allowRoots($this->builder->root());
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));

        $this->owner = $this->makeUser();
        $this->decoy = $this->standIn();
        $this->decoy->register('Decoy D', ['decoy-model']);
        $this->decoy->assignToEveryRole((string) $this->owner->id);
        $this->decoy->answer(ModelStandIn::ok('The decoy answered.'));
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

    #[Test]
    public function unset_asks_no_server(): void
    {
        [$s, , $id] = $this->owedNote();
        $this->actingAs($this->owner)->deleteJson($this->api('/settings/analysis-model'))->assertStatus(200);

        $this->assertSame('no_model', $this->describeAndWork());

        $this->assertSame([], self::noteRequests($s), 'no note request to S');
        $this->assertSame(
            ['code' => 'no_model', 'message' => self::reasonSentences()['no_model']],
            $this->shownProject($id)['summary_pending_reason'],
            'the note waits for a model'
        );
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_deleted_server_is_gone_and_asks_no_server(): void
    {
        [$s, $server, $id] = $this->owedNote();
        $server->delete();

        $this->assertSame('no_model', $this->describeAndWork(), 'no run without a live server');

        $this->assertSame([], self::noteRequests($s), 'no note request to the deleted server');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true));
        $this->assertSame(
            ['code' => 'server_gone', 'message' => self::reasonSentences()['server_gone']],
            $this->shownProject($id)['summary_pending_reason'],
            'the note says the server is gone'
        );
        $this->assertDecoyUntouched();
    }

    #[Test]
    public function a_renamed_server_is_still_the_one_asked(): void
    {
        [$s, $server, $id] = $this->owedNote([ModelStandIn::ok('Written by the renamed server.')]);
        $server->update(['name' => 'Renamed S']);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();
        $this->assertDecoyUntouched();

        $this->oneNoteRequest($s);
        $this->assertSame(self::MODEL, self::noteRequests($s)[0]['model'], 'the chosen model');
        $note = $this->notesOf($id)[0];
        $this->assertSame('Written by the renamed server.', $note['text']);
        $this->assertSame(self::MODEL, $note['model']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function failures(): array
    {
        return [
            'unreachable' => ['unreachable', 'The model server could not be reached.'],
            'timed out'   => ['timed_out', 'The model server did not answer in time.'],
            'HTTP 500'    => ['server_error', 'The model server refused or failed the request (HTTP 500).'],
            'unusable'    => ['unusable', 'The model server\'s answer could not be used.'],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failing_server_is_asked_alone(string $failure, string $sentence): void
    {
        [$s, $server, $id] = $this->owedNote();
        if ($failure === 'unreachable') {
            $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
        } else {
            $s->answer(match ($failure) {
                'timed_out'    => ModelStandIn::delay(3),
                'server_error' => ModelStandIn::status(500),
                default        => ModelStandIn::empty(),
            });
        }
        if ($failure === 'timed_out') {
            config(['llm-client.providers.openai.timeout' => 1]);
        }

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();
        $this->assertDecoyUntouched();

        $this->assertSame($sentence, $this->locationRow($id)['note_reason'], 'the note attempt failed on S');
        $this->assertSame([], $this->notesOf($id, allowEmpty: true));
        if ($failure === 'unreachable') {
            $this->assertSame([], self::noteRequests($s), 'nothing reached the stand-in');
        } else {
            $this->oneNoteRequest($s);
        }
    }

    #[Test]
    public function a_reached_ceiling_asks_no_server(): void
    {
        [$s, $server, $id] = $this->owedNote();

        // The owner spends past a stop-mode ceiling with one real Test.
        $this->app->make(ModelPriceService::class)->setPrice(
            ProviderType::OpenAI->value,
            self::MODEL,
            ['reused_input_rate' => '0.00000000', 'fresh_input_rate' => '100000.00000000', 'output_rate' => '0.00000000'],
            Carbon::now()->subHour(),
        );
        $this->spend($server);
        $this->app->make(SpendingCeilingService::class)->upsert(BudgetScope::User, (string) $this->owner->id, [
            'amount'           => '5.00',
            'period_type'      => 'day',
            'enforcement_mode' => 'stop',
        ]);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $this->assertSame(self::SPENDING, $this->locationRow($id)['note_reason'], 'the ceiling refused the note');
        $this->assertSame([], self::noteRequests($s), 'no note request to S');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'not counted');
        $this->assertDecoyUntouched();
    }

    // ------------------------------------------------------------------

    /**
     * S chosen (answering the description, then $noteAnswers), a
     * repository of the owner described, then a commit seen by the scan:
     * a note is owed.
     *
     * @param list<array<string, mixed>> $noteAnswers
     * @return array{0: ModelStandIn, 1: Server, 2: string}
     */
    private function owedNote(array $noteAnswers = []): array
    {
        $noteAnswers = $noteAnswers === [] ? [ModelStandIn::ok('A note.')] : $noteAnswers;
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.'), ...$noteAnswers], self::MODEL, [self::MODEL], 'S');
        $dir = $this->builder->repo('target');
        $id = $this->addAndCheck($dir, $this->owner);
        $this->describedFirst($id, $s);

        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt(null, $id);
        $this->assertNotNull($this->locationRow($id)['note_owed_since'], 'premise: a note is owed');

        return [$s, $server, $id];
    }

    /** One answered Test as the owner, so the owner has spent. */
    private function spend(Server $server): void
    {
        $before = DB::table('usage_records')->where('user_id', (string) $this->owner->id)->count();
        $this->actingAs($this->owner)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => (string) $server->id,
            'model'     => self::MODEL,
        ])->assertStatus(202);
        $this->workQueueOnce();

        $response = $this->actingAs($this->owner)->getJson($this->api('/settings/analysis-model/test'));
        $this->assertSame('succeeded', $response->json('state'), 'premise: the test spent');
        $this->assertSame($before + 1, DB::table('usage_records')->where('user_id', (string) $this->owner->id)->count(), 'premise: the owner has usage');
    }

    private function assertDecoyUntouched(): void
    {
        $this->assertSame([], $this->decoy->requests(), 'the server assigned to every role is never asked');
    }
}
