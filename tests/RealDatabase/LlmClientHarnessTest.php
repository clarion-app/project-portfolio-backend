<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * The real-database harness runs llm-client's migrations together with the
 * package's, on the same throwaway MariaDB it verified empty first, so
 * llm-client's real one-shot request path writes its records on the
 * production engine.
 */
#[Group('real-db')]
class LlmClientHarnessTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['users'];

    private ?ModelStandIn $standIn = null;

    protected function tearDown(): void
    {
        $this->standIn?->stop();
        $this->standIn = null;

        parent::tearDown();
    }

    #[Test]
    public function llm_client_and_package_migrations_ran_on_the_verified_empty_database(): void
    {
        $this->assertReady();

        $this->assertNotNull($this->verdict, 'the isolation guard checked the database before migrating');
        $this->assertTrue($this->verdict->isolated, 'the guard found the generated, empty schema');

        foreach (['usage_records', 'llm_servers', 'language_models'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "llm-client's migration made {$table}");
        }
        foreach (RealDatabaseTestCase::PORTFOLIO_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "the package migration made {$table}");
        }

        $migrations = DB::table('migrations')->pluck('migration')->all();
        $this->assertContains('2026_12_08_000000_add_source_to_usage_records_table', $migrations, "llm-client's one-shot migration is recorded");
        $this->assertContains('2026_12_08_000001_create_project_portfolio_tables', $migrations, "the package's migration is recorded");

        foreach (RealDatabaseTestCase::LLM_CLIENT_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "the truncation list names a real llm-client table: {$table}");
        }
    }

    #[Test]
    public function one_ask_through_a_stand_in_writes_a_usage_record_on_mariadb(): void
    {
        $this->assertReady();

        $this->standIn = ModelStandIn::start();
        $this->standIn->answer(ModelStandIn::ok('A personal assistant written in PHP.'));
        $server = $this->standIn->register('Stand-in S', ['portfolio-model']);
        $user = $this->makeUser();

        $result = $this->app->make(OneShotModelRequests::class)->ask(new OneShotRequest(
            userId: (string) $user->id,
            source: 'project-portfolio',
            serverId: (string) $server->id,
            model: 'portfolio-model',
            instructions: 'Describe the project in one sentence.',
            text: 'Name: demo. Language: PHP.',
        ));

        $this->assertTrue($result->succeeded(), 'the request was answered: '.($result->reason ?? ''));
        $this->assertSame('A personal assistant written in PHP.', $result->text);
        $this->assertCount(1, $this->standIn->requests(), 'the stand-in received the one request');

        $records = DB::table('usage_records')->get();
        $this->assertCount(1, $records, 'exactly one usage record');
        $record = $records->first();
        $this->assertSame((string) $result->usageRecordId, (string) $record->id);
        $this->assertSame((string) $user->id, (string) $record->user_id);
        $this->assertSame('project-portfolio', $record->source);
        $this->assertNull($record->conversation_id);
        $this->assertSame((string) $server->id, (string) $record->server_id);
    }

    /**
     * A user row. The backend's migrations are not part of this harness, so
     * its users table is declared here, on the throwaway database only.
     */
    private function makeUser(): User
    {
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

        $id = (string) Str::uuid();

        return User::forceCreate([
            'id' => $id,
            'name' => 'Harness User',
            'email' => 'harness-'.$id.'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }
}
