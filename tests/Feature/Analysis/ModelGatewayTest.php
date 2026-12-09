<?php

namespace Tests\Feature\Analysis;

use ClarionApp\ProjectPortfolio\Analysis\ModelGateway;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\TestCase;

/**
 * The package's one way to a model goes through llm-client's real one-shot
 * request to exactly the named server and model: one request, no tools,
 * the given instructions and text, usage recorded for the given user under
 * the package's source with no conversation. A decoy server assigned to
 * every conversation role, for the user and the installation, is never
 * contacted.
 */
class ModelGatewayTest extends TestCase
{
    private const MODEL = 'portfolio-model';

    private const INSTRUCTIONS = 'Describe the project in one sentence.';

    private const TEXT = 'README: A command-line tool for sorting photos.';

    /** @var list<ModelStandIn> */
    private array $standIns = [];

    protected function tearDown(): void
    {
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->standIns = [];

        parent::tearDown();
    }

    #[Test]
    public function one_request_reaches_the_named_server_and_model_and_never_the_decoy(): void
    {
        $user = $this->makeUser();
        $chosen = $this->standIn();
        $server = $chosen->register('Chosen S', [self::MODEL]);
        $chosen->answer(ModelStandIn::ok('Sorts photos by date.'));

        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $user->id);

        $result = $this->app->make(ModelGateway::class)->ask(
            (string) $user->id,
            (string) $server->id,
            self::MODEL,
            self::INSTRUCTIONS,
            self::TEXT,
        );

        $this->assertTrue($result->succeeded(), 'the request failed: '.($result->reason ?? ''));
        $this->assertSame('Sorts photos by date.', $result->text);

        $requests = $chosen->requests();
        $this->assertCount(1, $requests, 'exactly one request to the chosen server');
        $this->assertSame(self::MODEL, $requests[0]['model'], 'for the given model');
        $this->assertFalse($requests[0]['has_tools'], 'no tools');
        $this->assertSame(
            [
                ['role' => 'system', 'content' => self::INSTRUCTIONS],
                ['role' => 'user', 'content' => self::TEXT],
            ],
            $requests[0]['messages'],
            'the given instructions and text, nothing else',
        );

        $this->assertSame([], $decoy->requests(), 'the decoy assigned to every role is never contacted');
    }

    #[Test]
    public function the_usage_is_recorded_for_the_given_user_under_the_package_source(): void
    {
        $user = $this->makeUser();
        $chosen = $this->standIn();
        $server = $chosen->register('Chosen S', [self::MODEL]);

        $result = $this->app->make(ModelGateway::class)->ask(
            (string) $user->id,
            (string) $server->id,
            self::MODEL,
            self::INSTRUCTIONS,
            self::TEXT,
        );

        $this->assertTrue($result->succeeded(), 'the request failed: '.($result->reason ?? ''));

        $records = DB::table('usage_records')->get();
        $this->assertCount(1, $records, 'exactly one usage record');
        $record = $records->first();
        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame((string) $user->id, (string) $record->user_id);
        $this->assertSame('project-portfolio', $record->source);
        $this->assertNull($record->conversation_id, 'no conversation');
        $this->assertSame((string) $server->id, (string) $record->server_id);
    }

    #[Test]
    public function a_failing_server_is_asked_once_and_its_failure_is_returned(): void
    {
        $user = $this->makeUser();
        $chosen = $this->standIn();
        $server = $chosen->register('Chosen S', [self::MODEL]);
        $chosen->answer(ModelStandIn::status(500));

        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $user->id);

        $result = $this->app->make(ModelGateway::class)->ask(
            (string) $user->id,
            (string) $server->id,
            self::MODEL,
            self::INSTRUCTIONS,
            self::TEXT,
        );

        $this->assertFalse($result->succeeded());
        $this->assertSame('The model server refused or failed the request (HTTP 500).', $result->reason);
        $this->assertCount(1, $chosen->requests(), 'asked once, no retry');
        $this->assertSame([], $decoy->requests(), 'no fallback to the decoy');
    }

    private function standIn(): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->standIns[] = $standIn;

        return $standIn;
    }
}
