<?php

namespace Tests\Feature\Describe\Concerns;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Models\UsageRecord;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * The description run, driven the way production drives it: the setting
 * saved over HTTP, the scheduled `project-portfolio:describe` sweep through
 * Artisan, every job through the database queue (`queue:work --once`), the
 * model through llm-client's real one-shot request against a real stand-in
 * server, and the result read back over HTTP.
 *
 * A class using this trait also uses `Tests\Feature\Scan\Concerns\ScanChecks`
 * (add, addAndCheck, projectRow, locationRow) and calls stopStandIns() in
 * its tearDown.
 */
trait DescribeJourney
{
    /** @var list<ModelStandIn> */
    private array $describeStandIns = [];

    /** The fixed sentences that explain why a project's summary is pending. */
    protected static function reasonSentences(): array
    {
        return [
            'assistant_unavailable' => 'The assistant is not installed on this node, so descriptions cannot be written here.',
            'no_model'              => 'No analysis model is chosen on this node. Choose one in the portfolio\'s Settings.',
            'server_gone'           => 'The chosen model server no longer exists on this node. Choose another in the portfolio\'s Settings.',
            'limits_zero'           => 'Descriptions are turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen.',
            'in_progress'           => 'A description is being written now.',
            'server_backoff'        => 'The chosen model server failed recently. Descriptions resume after a short pause.',
            'once_an_hour'            => 'A project gets at most one new description an hour.',
            'daily_limit'           => 'This node has made its daily number of model requests. Descriptions continue as the count drops.',
            'waiting'               => 'Waiting for its turn. Model requests are made one at a time, a limited number each minute.',
        ];
    }

    /** A started stand-in model server, stopped by stopStandIns(). */
    protected function standIn(): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->describeStandIns[] = $standIn;

        return $standIn;
    }

    protected function stopStandIns(): void
    {
        foreach ($this->describeStandIns as $standIn) {
            $standIn->stop();
        }
        $this->describeStandIns = [];
    }

    /**
     * Start a stand-in, register it as $name with $models, give it $answers
     * as its script, and save it with $model as this node's analysis model
     * over HTTP (as $as, or a fresh user).
     *
     * @param list<array<string, mixed>> $answers the stand-in's script (empty: the default answer)
     * @param list<string> $models
     * @return array{0: ModelStandIn, 1: Server}
     */
    protected function chosenStandIn(array $answers = [], string $model = 'model-one', array $models = ['model-one', 'model-two'], string $name = 'S'): array
    {
        $standIn = $this->standIn();
        $server = $standIn->register($name, $models);
        if ($answers !== []) {
            $standIn->script(...$answers);
        }
        $this->chooseModel($server, $model);

        return [$standIn, $server];
    }

    /** Save $server/$model as this node's analysis model over HTTP. */
    protected function chooseModel(Server $server, string $model, ?User $as = null): void
    {
        $response = $this->actingAs($as ?? $this->makeUser())->putJson($this->api('/settings/analysis-model'), [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ]);
        $response->assertStatus(200);
    }

    /**
     * One scheduled describe sweep. It always exits 0 and prints its
     * outcome code (queued, no_model, limits_zero, backoff, busy,
     * daily_limit, nothing) as its one line of output.
     */
    protected function describe(): string
    {
        $exit = Artisan::call('project-portfolio:describe');
        $this->assertSame(0, $exit, 'the describe sweep always exits 0');

        return trim(Artisan::output());
    }

    /**
     * Work the database queue until it is empty, one `queue:work --once`
     * at a time. Returns the number of jobs worked; fails past $maxJobs.
     */
    protected function workUntilEmpty(int $maxJobs = 60): int
    {
        $worked = 0;
        while (DB::table('jobs')->count() > 0) {
            if (++$worked > $maxJobs) {
                $this->fail("the queue did not drain within {$maxJobs} jobs");
            }
            $this->workQueueOnce();
        }

        return $worked;
    }

    /** One sweep, then the queue worked until empty. Returns the sweep's outcome. */
    protected function describeAndWork(): string
    {
        $outcome = $this->describe();
        $this->workUntilEmpty();

        return $outcome;
    }

    /**
     * Move the clock to $at (default: 16 minutes on, past the scan interval)
     * and run one scan sweep, which must check $projectIds.
     */
    protected function scanAt(?Carbon $at = null, string ...$projectIds): void
    {
        $at = ($at ?? Carbon::now('UTC')->addMinutes(16))->copy()->startOfSecond();
        Carbon::setTestNow($at);
        $this->runScan();

        foreach ($projectIds as $projectId) {
            $this->assertSame(
                $at->toDateTimeString(),
                Carbon::parse($this->locationRow($projectId)['last_checked_at'])->toDateTimeString(),
                "premise: the sweep checked {$projectId}"
            );
        }
    }

    /** GET /projects/{id} as the project's owner (or $as); 200. */
    protected function shownProject(string $projectId, ?User $as = null): array
    {
        $as ??= User::find(DB::table('project_portfolio_projects')->where('id', $projectId)->value('user_id'));
        $this->assertNotNull($as, 'the owner exists');

        $response = $this->actingAs($as)->getJson($this->api('/projects/'.$projectId));
        $response->assertStatus(200);

        return $response->json();
    }

    /** GET /projects as $user; 200. */
    protected function listedProjects(User $user): array
    {
        $response = $this->actingAs($user)->getJson($this->api('/projects'));
        $response->assertStatus(200);

        return $response->json();
    }

    /** The text the stand-in received in one request: its messages' contents, joined. */
    protected static function requestText(array $request): string
    {
        return implode("\n", array_map(
            static fn (array $message): string => (string) ($message['content'] ?? ''),
            $request['messages'] ?? []
        ));
    }

    /** Assert $sentence is at most 255 characters and free of secrets and server text. */
    protected function assertSecretFree(string $sentence, ModelStandIn $standIn, Server $server): void
    {
        $this->assertLessThanOrEqual(255, mb_strlen($sentence));
        foreach ([ModelStandIn::TOKEN, 'secret', 'SECRET', 'user:', $standIn->hostPort(), 'rejected key', (string) $server->id] as $leak) {
            $this->assertStringNotContainsString($leak, $sentence, "no {$leak} in the sentence");
        }
    }

    /**
     * Run $action once, inside the next job that asks a model, after the
     * model server has answered and before the job records the answer: at
     * the moment llm-client's usage record for the request is created, once
     * that write has committed. The fast suite's in-memory database cannot
     * be reached from another process, so this is where "during the
     * request" happens here; the real-engine tests hold the stand-in's
     * answer on a FIFO instead.
     *
     * The returned object's `ran` is true once $action has run, and
     * `error` holds the class and message of anything it threw (the job
     * would otherwise swallow it).
     */
    protected function duringTheRequest(callable $action): \stdClass
    {
        $state = new \stdClass();
        $state->armed = true;
        $state->ran = false;
        $state->error = null;

        UsageRecord::created(static function () use ($state, $action): void {
            if (! $state->armed) {
                return;
            }
            $state->armed = false;

            DB::afterCommit(static function () use ($state, $action): void {
                try {
                    $action();
                } catch (\Throwable $e) {
                    $state->error = $e::class.': '.$e->getMessage();
                }
                $state->ran = true;
            });
        });

        return $state;
    }

    /** The action given to duringTheRequest() ran, and threw nothing. */
    protected function assertRanDuringTheRequest(\stdClass $state): void
    {
        $this->assertNull($state->error, 'the action during the request threw');
        $this->assertTrue($state->ran, 'premise: the action ran during the request');
    }

    /** The node's run lane row (fails when absent). */
    protected function lane(string $nodeId = self::NODE_A): array
    {
        $lane = DB::table('project_portfolio_describe_lanes')->where('node_id', $nodeId)->first();
        $this->assertNotNull($lane, "a run lane exists for {$nodeId}");

        return (array) $lane;
    }
}
