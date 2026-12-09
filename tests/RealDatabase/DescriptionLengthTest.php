<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;

/**
 * Lengths on strict MariaDB, through the real paths: the setting saved
 * over HTTP, the describe sweep through Artisan, both jobs through the
 * database queue and llm-client's real request against a stand-in. A
 * 3,000-character answer of 4-byte characters is stored as 1,000; a
 * 255-character multibyte model name is stored in the setting, in the
 * description's model and in the model test; a 300-character one is
 * refused; real failure sentences fit their columns and carry no secret.
 */
#[Group('real-db')]
class DescriptionLengthTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['jobs', 'users'];

    private ?ProjectFixtures $fixtures = null;

    /** @var list<ModelStandIn> */
    private array $standIns = [];

    private ?User $user = null;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // A real database queue on the provisioned connection.
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 90,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->skippedClass) {
            $this->ensureTables();
            $this->fixtures = new ProjectFixtures();
            $this->app['config']->set('project-portfolio.allowed_roots', $this->fixtures->root());
            $this->user = $this->makeRealUser();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->standIns = [];
        $this->fixtures?->cleanup();
        $this->fixtures = null;
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_long_answer_of_four_byte_characters_is_stored_as_1000(): void
    {
        $this->assertReady();
        $projectId = $this->checkedProject();
        $server = $this->standIn([ModelStandIn::ok(str_repeat('😀', 3000))], ['model-one']);
        $this->save($server, 'model-one')->assertStatus(200);

        $this->describeAndWork();

        $row = DB::table('project_portfolio_projects')->where('id', $projectId)->first();
        $this->assertSame(str_repeat('😀', 1000), $row->description, 'cut to 1,000 characters and stored whole');
        $this->assertSame('model-one', $row->description_model);
    }

    #[Test]
    public function the_longest_model_name_is_stored_everywhere_it_is_written(): void
    {
        $this->assertReady();
        $model = str_repeat('𝔪', 250).'模型-ü-'; // 255 characters, multibyte
        $this->assertSame(255, mb_strlen($model), 'premise: 255 characters');
        $projectId = $this->checkedProject();
        $server = $this->standIn([ModelStandIn::ok('Described.')], [$model]);

        $this->save($server, $model)->assertStatus(200);
        $this->assertSame($model, DB::table('project_portfolio_settings')->where('node_id', self::NODE_A)->value('model'), 'the setting');

        $this->describeAndWork();
        $this->assertSame($model, DB::table('project_portfolio_projects')->where('id', $projectId)->value('description_model'), 'the description\'s model');

        $this->test($server, $model);
        $test = DB::table('project_portfolio_model_tests')->where('user_id', (string) $this->user->id)->first();
        $this->assertSame($model, $test->model, 'the model test');
        $this->assertSame('succeeded', $test->state);
    }

    #[Test]
    public function a_300_character_model_name_is_refused(): void
    {
        $this->assertReady();
        $server = $this->standIn([], ['model-one']);
        $model = str_repeat('m', 300);

        foreach (['PUT' => $this->save($server, $model), 'POST test' => $this->requestTest($server, $model)] as $what => $response) {
            $response->assertStatus(422);
            $this->assertSame('model_too_long', $response->json('reason'), $what);
        }
        $this->assertSame(0, DB::table('project_portfolio_settings')->whereNotNull('model')->count(), 'nothing stored');
        $this->assertSame(0, DB::table('project_portfolio_model_tests')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function failures(): array
    {
        return [
            'HTTP 500 with a long, token-echoing body' => ['server_error', 'The model server refused or failed the request (HTTP 500).'],
            'unreachable'                              => ['unreachable', 'The model server could not be reached.'],
            'timed out'                                => ['timed_out', 'The model server did not answer in time.'],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function failure_sentences_fit_their_columns_and_carry_no_secret(string $failure, string $sentence): void
    {
        $this->assertReady();
        $projectId = $this->checkedProject();
        $s = $this->startStandIn();
        $server = $s->register('S', ['model-one'], $failure === 'unreachable' ? ModelStandIn::closedPortUrl() : null);
        $s->answer($failure === 'timed_out'
            ? ModelStandIn::delay(3)
            : ModelStandIn::status(500, 'rejected key {authorization} at host {host} user:secret '.str_repeat('body-text ', 500)));
        if ($failure === 'timed_out') {
            $this->app['config']->set('llm-client.providers.openai.timeout', 1);
        }
        $this->save($server, 'model-one')->assertStatus(200);

        $this->describeAndWork();
        $describeReason = (string) DB::table('project_portfolio_locations')->where('project_id', $projectId)->value('describe_reason');

        if ($failure === 'timed_out') {
            $this->waitUntilAnswered($s);
        }
        $this->test($server, 'model-one');
        $testReason = (string) DB::table('project_portfolio_model_tests')->where('user_id', (string) $this->user->id)->value('reason');

        foreach (['describe_reason' => $describeReason, 'model_tests.reason' => $testReason] as $column => $text) {
            $this->assertSame($sentence, $text, "{$column} holds the fixed sentence");
            $this->assertLessThanOrEqual(255, mb_strlen($text));
            foreach ([ModelStandIn::TOKEN, 'secret', 'SECRET', 'user:', $s->hostPort(), 'rejected key', 'body-text', (string) $server->id] as $leak) {
                $this->assertStringNotContainsString($leak, $text, "no {$leak} in {$column}");
            }
        }
    }

    // ------------------------------------------------------------------

    /** A plain project with a README, added over HTTP and checked through the queue. */
    private function checkedProject(): string
    {
        $dir = $this->fixtures->plainDir('length-'.Str::random(6));
        file_put_contents($dir.'/README.md', "A project on strict MariaDB.\n");

        $response = $this->actingAs($this->user)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $this->workQueueOnce();
        $this->assertNotNull(
            DB::table('project_portfolio_locations')->where('project_id', $response->json('id'))->value('material_fingerprint'),
            'premise: the check found material'
        );

        return (string) $response->json('id');
    }

    private function startStandIn(): ModelStandIn
    {
        $standIn = ModelStandIn::start();
        $this->standIns[] = $standIn;

        return $standIn;
    }

    /** A stand-in registered as S with $models, answering $answers. */
    private function standIn(array $answers, array $models): Server
    {
        $standIn = $this->startStandIn();
        $server = $standIn->register('S', $models);
        if ($answers !== []) {
            $standIn->script(...$answers);
        }

        return $server;
    }

    private function save(Server $server, string $model): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->putJson('/api/clarion-app/project-portfolio/settings/analysis-model', [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ]);
    }

    private function requestTest(Server $server, string $model): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->postJson('/api/clarion-app/project-portfolio/settings/analysis-model/test', [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ]);
    }

    /** POST a test and run its job. */
    private function test(Server $server, string $model): void
    {
        $this->requestTest($server, $model)->assertStatus(202);
        $this->workQueueOnce();
    }

    /** One describe sweep (it must start a run), then the queue worked until empty. */
    private function describeAndWork(): void
    {
        $this->assertSame(0, Artisan::call('project-portfolio:describe'));
        $this->assertSame('queued', trim(Artisan::output()), 'the sweep starts a run');

        for ($jobs = 0; DB::table('jobs')->count() > 0; $jobs++) {
            $this->assertLessThan(20, $jobs, 'the queue drains');
            $this->workQueueOnce();
        }
    }

    /** One real queue worker takes one job off the database queue, with fresh scoped instances. */
    private function workQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');
        $this->app->forgetScopedInstances();

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => 'default',
        ]);
    }

    /** Wait (up to 10 s) until every request the stand-in received has been answered. */
    private function waitUntilAnswered(ModelStandIn $standIn): void
    {
        $deadline = microtime(true) + 10.0;
        while (in_array(null, array_column($standIn->requests(), 'ended_at'), true) && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertNotContains(null, array_column($standIn->requests(), 'ended_at'), 'the stand-in finished its late answer');
    }

    /** The queue and users tables, on the throwaway database only. */
    private function ensureTables(): void
    {
        if (!Schema::hasTable('jobs')) {
            DB::statement('CREATE TABLE jobs (
                id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                queue varchar(255) NOT NULL,
                payload longtext NOT NULL,
                attempts tinyint unsigned NOT NULL,
                reserved_at int unsigned NULL,
                available_at int unsigned NOT NULL,
                created_at int unsigned NOT NULL
            )');
        }
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    private function makeRealUser(): User
    {
        $id = (string) Str::uuid();

        return User::forceCreate([
            'id'       => $id,
            'name'     => 'Length User',
            'email'    => 'length-'.$id.'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }
}
