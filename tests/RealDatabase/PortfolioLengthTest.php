<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ProjectFixtures;

/**
 * Q-R2 (first part): every string column written from disk or from a user
 * holds its longest value on the real engine (strict MariaDB). The longest
 * name and directory name through `POST /projects` (the add cuts them); the
 * longest branch, commit subject, manifest name and description, and the 12
 * longest `Languages` names (produced by real files with those extensions)
 * through the real check.
 */
#[Group('real-db')]
class PortfolioLengthTest extends RealDatabaseTestCase
{
    /** The queue table the check is driven through, truncated before each test. */
    protected array $seedTables = ['jobs'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // A real database queue on the provisioned connection, so the check
        // can be driven with queue:work --once.
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 90,
            'after_commit' => false,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->skippedClass) {
            $this->ensureJobsTable();
        }
    }

    public function test_the_longest_name_and_directory_name_are_stored_through_the_add(): void
    {
        $this->assertReady();
        $fixtures = new ProjectFixtures();
        try {
            // A directory whose basename is 255 characters (the longest
            // directory_name); the name is cut to 120.
            $dir = $fixtures->plainDir(str_repeat('a', 255));
            $this->app['config']->set('project-portfolio.allowed_roots', $dir);
            $user = $this->makeRealUser();

            $response = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
            $response->assertStatus(201, $response->getContent());

            $row = DB::table('project_portfolio_projects')->where('id', $response->json('id'))->first();
            $this->assertSame(255, strlen((string) $row->directory_name), 'the longest directory_name is stored');
            $this->assertSame(120, strlen((string) $row->name), 'the name is cut to 120');
        } finally {
            $fixtures->cleanup();
        }
    }

    public function test_the_longest_branch_commit_subject_and_manifest_values_are_stored_through_the_check(): void
    {
        $this->assertReady();
        $fixtures = new ProjectFixtures();
        try {
            $dir = $fixtures->plainDir('code');
            // A git repository with a 250-character branch (the longest a real
            // repository can have: the ref's .lock filename is bounded at 255
            // bytes) and a 255-character commit subject, plus a manifest with a
            // 120-character name and a 500-character description.
            $this->git($dir, ['init', '-b', str_repeat('b', 250)]);
            file_put_contents($dir.'/composer.json', json_encode([
                'name'        => str_repeat('m', 120),
                'description' => str_repeat('d', 500),
            ]));
            file_put_contents($dir.'/a.php', '<?php');
            $this->commit($dir, str_repeat('s', 255));
            $this->app['config']->set('project-portfolio.allowed_roots', $dir);
            $user = $this->makeRealUser();

            $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir])->assertStatus(201);
            $this->workQueueOnce();

            $row = DB::table('project_portfolio_projects')->first();
            $this->assertSame(250, strlen((string) $row->git_branch), 'the longest branch a real repository can have is stored');
            $this->assertSame(255, strlen((string) $row->git_last_commit_subject), 'the longest commit subject is stored');
            $this->assertSame(120, strlen((string) $row->manifest_name), 'the longest manifest name is stored');
            $this->assertSame(500, strlen((string) $row->manifest_description), 'the longest manifest description is stored');
        } finally {
            $fixtures->cleanup();
        }
    }

    public function test_the_twelve_longest_language_names_are_stored_through_the_check(): void
    {
        $this->assertReady();
        $fixtures = new ProjectFixtures();
        try {
            $dir = $fixtures->plainDir('code');
            // The 12 longest Languages names, produced by real files with
            // those extensions (or names).
            $files = [
                'Dockerfile' => 'FROM scratch',
                'a.js'       => 'console.log(1);',
                'a.ps1'      => 'Write-Host 1',
                'a.ts'       => 'const x: number = 1;',
                'a.tf'       => 'resource "null_resource" "x" {}',
                'Makefile'   => "all:\n\techo hi\n",
                'a.md'       => '# hi',
                'a.clj'      => '(ns x)',
                'a.hs'       => 'main = putStrLn "hi"',
                'a.ex'       => 'IO.puts "hi"',
                'a.erl'      => '-module(x).',
                'a.kt'       => 'fun main() {}',
            ];
            foreach ($files as $name => $content) {
                file_put_contents($dir.'/'.$name, $content);
            }
            $this->app['config']->set('project-portfolio.allowed_roots', $dir);
            $user = $this->makeRealUser();

            $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir])->assertStatus(201);
            $this->workQueueOnce();

            $row = DB::table('project_portfolio_projects')->first();
            $this->assertNotNull($row->languages, 'the languages column is set by the check');
            $languages = json_decode((string) $row->languages, true);
            $this->assertCount(12, $languages, 'the 12 longest language names are stored');
            $this->assertLessThanOrEqual(512, strlen((string) $row->languages), 'the languages column holds the worst case');
            $expected = ['Dockerfile', 'JavaScript', 'PowerShell', 'TypeScript', 'Terraform', 'Makefile', 'Markdown', 'Clojure', 'Haskell', 'Elixir', 'Erlang', 'Kotlin'];
            sort($languages);
            sort($expected);
            $this->assertSame($expected, $languages, 'the 12 longest language names');
        } finally {
            $fixtures->cleanup();
        }
    }

    public function test_the_longest_error_sentence_is_stored_by_a_real_failure(): void
    {
        $this->assertReady();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root; a mode-000 directory is still readable');
        }

        $fixtures = new ProjectFixtures();
        try {
            $dir = $fixtures->gitRepo('repo');
            $this->app['config']->set('project-portfolio.allowed_roots', $dir);
            $user = $this->makeRealUser();

            $response = $this->actingAs($user)->post('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
            $response->assertStatus(201, $response->getContent());
            $projectId = $response->json('id');

            $fixtures->chmod000($dir); // the check now fails unreadable
            $this->workQueueOnce();

            $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $projectId)->first();
            $this->assertSame('unreadable', $row->error_code, 'the real failure is unreadable');
            $this->assertSame(
                'That directory cannot be read. The operating system account that runs Clarion\'s background work needs read access to it.',
                $row->error_message,
                'the longest error sentence is stored on strict MariaDB'
            );
            $this->assertSame(120, strlen((string) $row->error_message), 'the longest error sentence is 120 characters');
        } finally {
            $fixtures->cleanup();
        }
    }

    // ------------------------------------------------------------------

    /** One real queue worker takes one job off the database queue. */
    private function workQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => 'default',
        ]);
    }

    private function ensureJobsTable(): void
    {
        if (DB::getSchemaBuilder()->hasTable('jobs')) {
            return;
        }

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

    private function makeRealUser(): \ClarionApp\Backend\Models\User
    {
        $user = new \ClarionApp\Backend\Models\User();
        $user->id = (string) \Illuminate\Support\Str::uuid();
        $user->name = 'Length User';
        $user->email = \Illuminate\Support\Str::random(10).'@example.test';
        $user->password = 'not-a-real-hash';

        return $user;
    }

    /** Run git in $cwd with an isolated config (the test's own git). */
    private function git(string $cwd, array $args): string
    {
        $process = new \Symfony\Component\Process\Process(
            array_merge(['git'], $args),
            $cwd,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(120);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /** Stage everything and commit under the fixed identity. */
    private function commit(string $dir, string $message): void
    {
        $env = [
            'GIT_AUTHOR_NAME'     => 'Fixture Author',
            'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
            'GIT_COMMITTER_NAME'  => 'Fixture Author',
            'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_SYSTEM'   => '/dev/null',
        ];
        foreach ([['git', 'add', '-A'], ['git', 'commit', '-m', $message]] as $args) {
            $process = new \Symfony\Component\Process\Process($args, $dir, $env);
            $process->setTimeout(120);
            $process->mustRun();
        }
    }
}
