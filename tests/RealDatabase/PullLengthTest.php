<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\DescribesOnTheRealQueue;
use Tests\RealDatabase\Concerns\Forks;
use Tests\RealDatabase\Concerns\PullsOnTheRealQueue;
use Tests\Support\HttpStandIn;
use Tests\Support\PullSnapshot;

/**
 * The pull's stored text on MariaDB in strict mode, produced by the real
 * paths (Pull now over HTTP, the job through the database queue, real git
 * against real repositories and a real http stand-in): a refusal naming
 * five long file names of four-byte characters and more, git's own line
 * from a real failed fetch of a 300-character address carrying a user
 * and password, and a pull of a branch whose name and remote ref are
 * four-byte characters. Every write is accepted by the strict engine,
 * every stored message is at most 255 characters, cut on a character
 * boundary, read back byte for byte, shown unchanged by the Project
 * resource, and carries no secret.
 */
#[Group('real-db')]
class PullLengthTest extends RealDatabaseTestCase
{
    use Forks;
    use DescribesOnTheRealQueue;
    use PullsOnTheRealQueue;

    /** A four-byte character (U+1D538). */
    private const WIDE = "\u{1D538}";

    protected array $seedTables = self::DESCRIBE_SEED_TABLES;

    /** @var list<HttpStandIn> */
    private array $standIns = [];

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
            $this->setUpPulling();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->standIns = [];
        $this->tearDownPulling();
        $this->tearDownDescribing();
        parent::tearDown();
        $this->assertNoProcessLeft();
    }

    #[Test]
    public function the_engine_is_strict(): void
    {
        $this->assertReady();
        $mode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        $this->assertTrue(
            str_contains($mode, 'STRICT_TRANS_TABLES') || str_contains($mode, 'STRICT_ALL_TABLES'),
            "the connection runs in strict mode ({$mode})"
        );
    }

    #[Test]
    public function uncommitted_changes_to_seven_long_four_byte_names_are_named_five_and_cut_to_255_characters(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $repos = $this->repos();
        $names = [];
        foreach (range('a', 'g') as $letter) {
            $names[] = $letter.str_repeat(self::WIDE, 59);
        }
        $this->assertSame(60, mb_strlen($names[0]), 'premise: each name is 60 characters');
        $this->assertSame(237, strlen($names[0]), 'premise: of four-byte characters');

        $bare = $repos->bareRemote('names-remote');
        $pusher = $repos->pusher($bare, 'names-pusher');
        $repos->pushCommits($pusher, 1, array_fill_keys($names, "first\n"));
        $dir = $repos->clone($bare, 'names');
        $id = $this->addProject($dir, $owner);
        $repos->pushCommits($pusher, 1, array_fill_keys($names, "second\n"));
        foreach ($names as $name) {
            file_put_contents($dir.'/'.$name, "mine\n");
        }
        $before = PullSnapshot::take($dir);

        $this->pullNowAndWork($id, $owner);

        $full = 'Not pulled: uncommitted changes to files the update would change are in the way: '
            .implode(', ', array_slice($names, 0, 5)).' and 2 more.';
        $this->assertGreaterThan(255, mb_strlen($full), 'premise: the whole sentence is longer than 255 characters');
        $row = $this->pullRow($id);
        $this->assertSame('uncommitted_in_way', $row['pull_result']);
        $this->assertStoredMessage($id, mb_substr($full, 0, 255, 'UTF-8'));
        $this->assertGreaterThan(255, strlen($row['pull_message']), 'premise: more bytes than characters were stored');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function gits_line_from_a_real_failed_fetch_of_a_300_character_address_with_a_password_is_stored_cut_and_secret_free(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $repos = $this->repos();
        $remote = HttpStandIn::slow(0);
        $this->standIns[] = $remote;

        $bare = $repos->bareRemote('long-remote');
        $dir = $repos->clone($bare, 'long');
        $base = (string) preg_replace('#^http://#', 'http://user:s3cr3t@', $remote->url('/'));
        $address = $base.str_repeat(self::WIDE, 300 - mb_strlen($base) - 4).'.git';
        $this->assertSame(300, mb_strlen($address), 'premise: a 300-character address');
        $repos->remoteAddress($dir, $address);
        $id = $this->addProject($dir, $owner);

        // Control: plain git's own text for the same fetch.
        $control = $repos->plainGit($dir, ['fetch', '--no-write-fetch-head', 'origin']);
        $this->assertNotSame(0, $control->getExitCode(), 'premise: the fetch fails');
        $this->assertStringContainsString('503', $control->getErrorOutput(), 'premise: the remote answered 503');
        $fatal = self::firstFatal($control->getErrorOutput());
        $this->assertGreaterThan(200, mb_strlen($fatal), 'premise: git\'s line is longer than the 200 characters kept of it');
        $this->assertStringNotContainsString('s3cr3t', $fatal, 'premise: git itself leaves the password out of its line');
        $before = PullSnapshot::take($dir);

        $this->pullNowAndWork($id, $owner);

        $row = $this->pullRow($id);
        $this->assertSame('fetch_failed', $row['pull_result']);
        $this->assertStoredMessage($id, 'Not pulled: the fetch failed: '.mb_substr($fatal, 0, 200, 'UTF-8'));
        foreach (['s3cr3t', 'user:'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $row['pull_message'], 'the stored message carries no secret');
        }
        $this->assertSame(1, (int) $row['pull_failures']);
        PullSnapshot::assertUnchanged($before);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_branch_and_remote_ref_of_four_byte_characters_are_pulled_and_stored(): void
    {
        $this->assertReady();
        $owner = $this->makeRealUser();
        $repos = $this->repos();
        $branch = 'feature-'.str_repeat(self::WIDE, 40);

        $bare = $repos->bareRemote('wide-remote');
        $pusher = $repos->pusher($bare, 'wide-pusher');
        $this->git($pusher, ['checkout', '-q', '-b', $branch]);
        $repos->pushCommits($pusher, 1, [], $branch);
        $dir = $repos->clone($bare, 'wide');
        $this->git($dir, ['fetch', '-q', 'origin']);
        $this->git($dir, ['checkout', '-q', '-b', $branch, '--track', 'origin/'.$branch]);
        $id = $this->addProject($dir, $owner);
        $new = $repos->pushCommits($pusher, 2, [], $branch);

        $this->pullNowAndWork($id, $owner);

        $row = $this->pullRow($id);
        $this->assertSame('pulled', $row['pull_result']);
        $this->assertStoredMessage($id, 'Pulled 2 commit(s) from its upstream.');
        $this->assertSame($new, $repos->head($dir));
        $this->assertSame($new, $repos->rev($dir, 'refs/remotes/origin/'.$branch));
        $this->assertSame(2, (int) $row['pull_commits']);
        $this->assertSame(0, (int) $row['pull_behind']);
        $this->assertNoFailedJobs();
    }

    // ------------------------------------------------------------------

    /** Add $dir over HTTP as $owner and run its first check. Returns the id. */
    private function addProject(string $dir, $owner): string
    {
        $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $this->workTheQueueOnce();
        $id = (string) $response->json('id');
        $this->assertSame('git', DB::table('project_portfolio_projects')->where('id', $id)->value('kind'), 'premise: a git project');

        return $id;
    }

    /** Pull now over HTTP, then its one job through the queue. */
    private function pullNowAndWork(string $id, $owner): void
    {
        $this->assertSame(202, $this->pullNow($id, $owner), 'premise: Pull now is accepted');
        $this->workTheQueueOnce();
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the pull job ran');
    }

    /**
     * The stored message is exactly $expected (at most 255 characters,
     * valid UTF-8, read back byte for byte), and the Project resource
     * shows it unchanged.
     */
    private function assertStoredMessage(string $id, string $expected): void
    {
        $stored = (string) DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_A)
            ->where('project_id', $id)
            ->value('pull_message');
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'), 'the stored message is valid UTF-8 (cut on a character boundary)');
        $this->assertLessThanOrEqual(255, mb_strlen($stored, 'UTF-8'), 'at most 255 characters');
        $this->assertSame(bin2hex($expected), bin2hex($stored), 'stored byte for byte');

        $owner = $this->ownerOf($id);
        $shown = $this->actingAs($owner)->getJson('/api/clarion-app/project-portfolio/projects/'.$id);
        $shown->assertStatus(200);
        $this->assertSame($stored, $shown->json('pull.result.message'), 'the Project resource shows the stored message');
    }

    private function ownerOf(string $id): \ClarionApp\Backend\Models\User
    {
        $owner = \ClarionApp\Backend\Models\User::find(DB::table('project_portfolio_projects')->where('id', $id)->value('user_id'));
        $this->assertNotNull($owner);

        return $owner;
    }

    /** Plain git in $dir; it must succeed. */
    private function git(string $dir, array $args): void
    {
        $process = $this->repos()->plainGit($dir, $args);
        $this->assertSame(0, $process->getExitCode(), 'git '.implode(' ', $args).': '.$process->getErrorOutput());
    }

    private static function firstFatal(string $text): string
    {
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (str_starts_with($line, 'fatal: ')) {
                return $line;
            }
        }
        self::fail("no fatal line in: {$text}");
    }
}
