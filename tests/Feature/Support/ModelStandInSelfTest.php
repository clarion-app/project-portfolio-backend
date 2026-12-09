<?php

namespace Tests\Feature\Support;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use ClarionApp\LlmClient\ValueObjects\OneShotResult;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\TestCase;

/**
 * The stand-in model server and the hand-declared llm-client tables are
 * enough for llm-client's real one-shot ask() to run end to end in the fast
 * suite: an answer, an HTTP failure, an unreachable server, the usage record
 * it writes, and the decoy left untouched.
 */
class ModelStandInSelfTest extends TestCase
{
    private const SOURCE = 'project-portfolio';

    private const MODEL = 'portfolio-model';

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
    public function an_answer_comes_back_from_the_stand_in_and_is_logged_once(): void
    {
        $user = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('Stand-in S', [self::MODEL]);
        $standIn->answer(ModelStandIn::ok('A tidy summary.'));

        $result = $this->ask((string) $user->id, (string) $server->id);

        $this->assertTrue($result->succeeded(), 'the request failed: '.($result->reason ?? ''));
        $this->assertSame('A tidy summary.', $result->text);

        $requests = $standIn->requests();
        $this->assertCount(1, $requests, 'the stand-in received exactly one request');
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('/v1/chat/completions', $requests[0]['path']);
        $this->assertSame(self::MODEL, $requests[0]['model']);
        $this->assertFalse($requests[0]['has_tools'], 'no tools were sent');
        $this->assertSame(
            [
                ['role' => 'system', 'content' => 'Describe the project in one sentence.'],
                ['role' => 'user', 'content' => 'Name: demo. Language: PHP.'],
            ],
            $requests[0]['messages'],
        );
        $this->assertSame('Bearer '.ModelStandIn::TOKEN, $requests[0]['authorization']);
        $this->assertNotNull($requests[0]['ended_at'], 'the answer was finished');
        $this->assertGreaterThanOrEqual($requests[0]['started_at'], $requests[0]['ended_at']);
    }

    #[Test]
    public function the_answer_writes_a_usage_record_for_the_user_with_the_source_and_no_conversation(): void
    {
        $user = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('Stand-in S', [self::MODEL]);

        $result = $this->ask((string) $user->id, (string) $server->id);

        $this->assertTrue($result->succeeded(), 'the request failed: '.($result->reason ?? ''));
        $records = DB::table('usage_records')->get();
        $this->assertCount(1, $records, 'exactly one usage record');
        $record = $records->first();
        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame((string) $user->id, (string) $record->user_id);
        $this->assertSame(self::SOURCE, $record->source);
        $this->assertNull($record->conversation_id);
        $this->assertSame((string) $server->id, (string) $record->server_id);
    }

    #[Test]
    public function an_http_500_gives_llm_clients_http_sentence_and_nothing_of_the_body(): void
    {
        $user = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('Stand-in S', [self::MODEL]);
        $standIn->answer(ModelStandIn::status(500, 'rejected key {authorization} at host {host} '.str_repeat('x', 5000)));

        $result = $this->ask((string) $user->id, (string) $server->id);

        $this->assertFalse($result->succeeded());
        $this->assertSame(OneShotFailureKind::ServerError, $result->failureKind);
        $this->assertSame('The model server refused or failed the request (HTTP 500).', $result->reason);
        $this->assertStringNotContainsString(ModelStandIn::TOKEN, $result->reason);
        $this->assertStringNotContainsString($standIn->hostPort(), $result->reason);
        $this->assertCount(1, $standIn->requests());
    }

    #[Test]
    public function a_closed_port_gives_llm_clients_unreachable_sentence(): void
    {
        $user = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('Unreachable U', [self::MODEL], ModelStandIn::closedPortUrl());

        $result = $this->ask((string) $user->id, (string) $server->id);

        $this->assertFalse($result->succeeded());
        $this->assertSame(OneShotFailureKind::Unreachable, $result->failureKind);
        $this->assertSame('The model server could not be reached.', $result->reason);
        $this->assertSame([], $standIn->requests(), 'the stand-in itself was not contacted');
    }

    #[Test]
    public function the_decoy_assigned_to_every_role_receives_nothing(): void
    {
        $user = $this->makeUser();
        $named = $this->standIn();
        $server = $named->register('Stand-in S', [self::MODEL]);
        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $user->id);

        $this->assertSame(6, DB::table('llm_role_assignments')->count(), 'three roles, for the user and for the installation');

        $result = $this->ask((string) $user->id, (string) $server->id);

        $this->assertTrue($result->succeeded(), 'the request failed: '.($result->reason ?? ''));
        $this->assertCount(1, $named->requests());
        $this->assertSame([], $decoy->requests(), 'the decoy was contacted');
    }

    #[Test]
    public function the_script_is_followed_in_order_and_its_last_answer_repeats(): void
    {
        $user = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('Stand-in S', [self::MODEL]);
        $standIn->script(ModelStandIn::ok('first'), ModelStandIn::long(40), ModelStandIn::empty());

        $first = $this->ask((string) $user->id, (string) $server->id);
        $second = $this->ask((string) $user->id, (string) $server->id);
        $third = $this->ask((string) $user->id, (string) $server->id);
        $fourth = $this->ask((string) $user->id, (string) $server->id);

        $this->assertSame('first', $first->text);
        $this->assertSame(40, mb_strlen((string) $second->text), 'long(40) is 40 characters');
        $this->assertSame(OneShotFailureKind::UnusableAnswer, $third->failureKind);
        $this->assertSame(OneShotFailureKind::UnusableAnswer, $fourth->failureKind, 'the last answer repeats');
        $this->assertCount(4, $standIn->requests());
    }

    #[Test]
    public function a_blocked_answer_waits_for_release_and_is_logged_on_arrival(): void
    {
        $user = $this->makeUser();
        $standIn = $this->standIn();
        $server = $standIn->register('Stand-in S', [self::MODEL]);
        $standIn->answer(ModelStandIn::blocked());

        // A second process releases the answer once the request has arrived;
        // until then the request is already in the log with no end time.
        $verdictFile = tempnam(sys_get_temp_dir(), 'standin-releaser-');
        try {
            $releaser = $this->forkReleaser($standIn, 'released text', $verdictFile);
            try {
                $result = $this->ask((string) $user->id, (string) $server->id);
            } finally {
                pcntl_waitpid($releaser, $status);
            }
            $verdict = (string) file_get_contents($verdictFile);
        } finally {
            @unlink($verdictFile);
        }

        $this->assertSame('waiting-unanswered', $verdict, 'the releaser saw the request waiting with no end time');
        $this->assertSame('released text', $result->text);
        $this->assertNotNull($standIn->requests()[0]['ended_at']);
    }

    /** A child process that releases the blocked answer and writes what it saw to $verdictFile. */
    private function forkReleaser(ModelStandIn $standIn, string $text, string $verdictFile): int
    {
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            $verdict = 'error';
            try {
                $deadline = microtime(true) + 10;
                while ($standIn->requests() === [] && microtime(true) < $deadline) {
                    usleep(20000);
                }
                $waiting = $standIn->requests();
                $standIn->release($text);
                $verdict = (count($waiting) === 1 && $waiting[0]['ended_at'] === null) ? 'waiting-unanswered' : 'not-waiting';
            } catch (\Throwable $e) {
                $verdict = 'error: '.$e::class;
            }
            file_put_contents($verdictFile, $verdict);
            // Leave without running the parent's shutdown functions (one of
            // them stops the stand-in) or PHPUnit's.
            posix_kill(getmypid(), SIGKILL);
        }

        return $pid;
    }

    private function standIn(): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->standIns[] = $standIn;

        return $standIn;
    }

    private function ask(string $userId, string $serverId): OneShotResult
    {
        return $this->app->make(OneShotModelRequests::class)->ask(new OneShotRequest(
            userId: $userId,
            source: self::SOURCE,
            serverId: $serverId,
            model: self::MODEL,
            instructions: 'Describe the project in one sentence.',
            text: 'Name: demo. Language: PHP.',
        ));
    }
}
