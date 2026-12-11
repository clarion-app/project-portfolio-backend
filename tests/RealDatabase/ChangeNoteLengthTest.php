<?php

namespace Tests\RealDatabase;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use ClarionApp\ProjectPortfolio\Notes\NoteListingCodec;
use ClarionApp\ProjectPortfolio\Scan\SecretPatterns;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * Change-note lengths on strict MariaDB, through the real paths: projects
 * added over HTTP and checked through the database queue, the setting
 * saved over HTTP, `project-portfolio:scan` and
 * `project-portfolio:describe` through Artisan, the note jobs through the
 * database queue and llm-client's real request against a stand-in, real
 * repositories and directories.
 *
 * A 3,000-character answer of 4-byte characters is stored as 600; a
 * 255-character model name of 4-byte characters is stored as the note's
 * model; every change kind is stored; a 300-character branch of 4-byte
 * characters is cut to 255 for the starting point, and hours of checks
 * with nothing changed owe no note, while a later commit is a commit, not
 * a branch switch; real failure sentences fit `note_reason` and carry no
 * secret; a listing of 5,000 files with 255-byte names is stored and
 * read back whole. A plain directory whose listing would encode above
 * 8 MiB, and a listing write the database refuses, both leave the scan's
 * own write committed, with a starting point and no listing; the next
 * note attempt for the former starts over without a request.
 */
#[Group('real-db')]
class ChangeNoteLengthTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['jobs', 'users'];

    private const MODEL = 'model-one';

    /** How every change-note request's instructions begin. */
    private const NOTE_INSTRUCTIONS_START = 'You write short change notes for the owner of a software project.';

    private const TRIGGER = 'pp_test_refuse_note_listing';

    private ?GitRepoBuilder $builder = null;

    /** @var list<ModelStandIn> */
    private array $standIns = [];

    private ?User $user = null;

    private Carbon $start;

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

        $this->start = Carbon::parse('2026-12-10 09:00:00', 'UTC');
        if (!$this->skippedClass) {
            $this->ensureTables();
            $this->builder = new GitRepoBuilder();
            $this->app['config']->set('project-portfolio.allowed_roots', $this->builder->root());
            $this->user = $this->makeRealUser();
            Carbon::setTestNow($this->start);
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->standIns as $standIn) {
                $standIn->stop();
            }
            $this->standIns = [];
            if (!$this->skippedClass && $this->migrated) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER);
            }
        } finally {
            $this->builder?->cleanup();
            $this->builder = null;
            Carbon::setTestNow();
            parent::tearDown();
        }
    }

    #[Test]
    public function a_long_answer_of_four_byte_characters_is_stored_as_600(): void
    {
        $this->assertReady();
        [$s] = $this->standIn([ModelStandIn::ok('Described.'), ModelStandIn::ok(str_repeat('😀', 3000))], [self::MODEL]);
        $id = $this->changedPlainProject($s, self::MODEL);

        $this->describeAndWork();

        $this->assertCount(1, $this->noteRequests($s), 'one note request');
        $note = $this->onlyNote($id);
        $this->assertSame(str_repeat('😀', 600), $note->text, 'cut to 600 characters and stored whole');
        $this->assertSame(self::MODEL, $note->model);
    }

    #[Test]
    public function the_longest_model_name_of_four_byte_characters_is_stored_as_the_notes_model(): void
    {
        $this->assertReady();
        $model = str_repeat('𝔪', 255);
        $this->assertSame(255, mb_strlen($model), 'premise: 255 characters');
        $this->assertSame(1020, strlen($model), 'premise: 4 bytes each');
        [$s] = $this->standIn([ModelStandIn::ok('Described.'), ModelStandIn::ok('A file was added.')], [$model]);
        $id = $this->changedPlainProject($s, $model);

        $this->describeAndWork();

        $this->assertCount(1, $this->noteRequests($s), 'one note request');
        $this->assertSame($model, $this->noteRequests($s)[0]['model'], 'asked for the chosen model');
        $this->assertSame($model, $this->onlyNote($id)->model, 'the note\'s model');
    }

    #[Test]
    public function every_change_kind_is_stored(): void
    {
        $this->assertReady();
        [$s, $server] = $this->standIn([ModelStandIn::ok('A note.')], [self::MODEL]);

        $commits = $this->builder->repo('commits');
        $switched = $this->builder->repo('switched');
        $rewritten = $this->builder->repo('rewritten');
        $this->builder->commit($rewritten, 'Second commit', ['second.txt' => "second\n"]);
        $uncommitted = $this->builder->repo('uncommitted');
        $plain = $this->builder->plainDir('files');
        file_put_contents($plain.'/README.md', "A plain project.\n");

        $ids = [];
        foreach (['commits' => $commits, 'branch_switched' => $switched, 'history_rewritten' => $rewritten, 'uncommitted' => $uncommitted, 'files' => $plain] as $kind => $dir) {
            $ids[$kind] = $this->add($dir);
        }
        $this->save($server, self::MODEL)->assertStatus(200);
        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->describeAndWork();
        $this->assertSame([], $this->noteRequests($s), 'premise: only descriptions so far');

        $this->builder->commit($commits, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->builder->branch($switched, 'feature');
        $this->builder->checkout($switched, 'feature');
        $this->builder->amend($rewritten, 'Second commit, reworded');
        file_put_contents($uncommitted.'/todo.txt', "todo\n");
        file_put_contents($plain.'/added.txt', "added\n");
        $this->scanAt($this->start->copy()->addMinutes(16), ...array_values($ids));

        $this->describeAndWork();

        $this->assertCount(5, $this->noteRequests($s), 'one note request each');
        foreach ($ids as $kind => $id) {
            $this->assertSame($kind, $this->onlyNote($id)->change_kind, "stored as {$kind}");
        }
    }

    #[Test]
    public function a_300_character_branch_is_cut_to_255_and_hours_of_checks_with_nothing_changed_owe_no_note(): void
    {
        $this->assertReady();
        // Five ref components of 4-byte characters: each stays within the
        // 255-byte file name a loose ref (with ".lock") may have.
        $branch = implode('/', [str_repeat('𝔟', 60), str_repeat('𝔠', 59), str_repeat('𝔡', 59), str_repeat('𝔢', 59), str_repeat('𝔣', 59)]);
        $this->assertSame(300, mb_strlen($branch), 'premise: 300 characters');
        $dir = $this->builder->repo('long-branch');
        $this->builder->branch($dir, $branch);
        $this->builder->checkout($dir, $branch);

        [$s, $server] = $this->standIn([ModelStandIn::ok('A note.')], [self::MODEL]);
        $id = $this->add($dir);

        $cut = mb_substr($branch, 0, 255);
        $location = $this->location($id);
        $this->assertSame($cut, $location->note_base_branch, 'the starting point holds the 255-character cut, byte for byte');
        $this->assertSame(strlen($cut), strlen((string) $location->note_base_branch));
        $this->assertSame($location->note_base_fingerprint, $location->note_seen_fingerprint, 'premise: nothing owed after the first check');

        $this->save($server, self::MODEL)->assertStatus(200);
        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->describeAndWork();

        for ($quarter = 1; $quarter <= 12; $quarter++) {
            $at = $this->start->copy()->addMinutes(1 + 15 * $quarter);
            $this->scanAt($at, $id);
            $this->assertSame('nothing', $this->sweep(), "no run with nothing changed ({$at->format('H:i')})");
            $this->assertNull($this->location($id)->note_owed_since, "no note owed ({$at->format('H:i')})");
        }
        $this->assertSame([], $this->noteRequests($s), 'no note request in three hours');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no note');

        // A commit on the same branch is a commit, not a branch switch.
        $this->builder->commit($dir, 'Add the parser', ['parser.php' => "<?php\n"]);
        $this->scanAt($this->start->copy()->addMinutes(1 + 15 * 13), $id);
        $this->describeAndWork();
        $this->assertCount(1, $this->noteRequests($s), 'one note request');
        $this->assertSame('commits', $this->onlyNote($id)->change_kind, 'the branch is the same branch on both sides');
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
    public function failure_sentences_fit_note_reason_and_carry_no_secret(string $failure, string $sentence): void
    {
        $this->assertReady();
        [$s, $server] = $this->standIn([ModelStandIn::ok('Described.')], [self::MODEL]);
        $id = $this->changedPlainProject($s, self::MODEL, function () use ($failure, $s, $server): void {
            if ($failure === 'unreachable') {
                $server->update(['server_url' => ModelStandIn::closedPortUrl()]);
            }
            $s->answer($failure === 'timed_out'
                ? ModelStandIn::delay(3)
                : ModelStandIn::status(500, 'rejected key {authorization} at host {host} user:secret '.str_repeat('body-text ', 500)));
            if ($failure === 'timed_out') {
                $this->app['config']->set('llm-client.providers.openai.timeout', 1);
            }
        });

        $this->describeAndWork();

        $reason = (string) $this->location($id)->note_reason;
        $this->assertSame($sentence, $reason, 'note_reason holds the fixed sentence');
        $this->assertLessThanOrEqual(255, mb_strlen($reason));
        foreach ([ModelStandIn::TOKEN, 'secret', 'SECRET', 'user:', $s->hostPort(), 'rejected key', 'body-text', (string) $server->id] as $leak) {
            $this->assertStringNotContainsString($leak, $reason, "no {$leak} in note_reason");
        }
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no note');
    }

    #[Test]
    public function a_listing_of_5000_files_with_255_byte_names_is_stored_and_read_back_whole(): void
    {
        $this->assertReady();
        $dir = $this->builder->plainDir('five-thousand');
        $paths = [];
        for ($i = 0; $i < 5000; $i++) {
            $name = sprintf('%05d-', $i).Str::lower(Str::random(249));
            $this->assertSame(255, strlen($name));
            file_put_contents($dir.'/'.$name, (string) $i);
            $paths[] = $name;
        }

        $id = $this->add($dir);

        $location = $this->location($id);
        $listing = $this->listing($id);
        $this->assertNotNull($listing, 'the listing is stored');
        $files = self::filesOf($dir, $paths);
        $this->assertSame($files, NoteListingCodec::decode((string) $listing->entries), 'read back whole');
        $this->assertSame(5000, (int) $listing->entry_count);
        $this->assertSame(0, (int) $listing->capped, 'not capped');
        $this->assertSame($location->note_base_fingerprint, $listing->fingerprint, 'the listing belongs to the starting point');
        $this->assertSame(NoteFingerprint::plain($files), $location->note_base_fingerprint);
    }

    #[Test]
    public function a_listing_above_8_mib_is_not_stored_the_scan_commits_and_the_next_attempt_starts_over(): void
    {
        $this->assertReady();
        [$s, $server] = $this->standIn([ModelStandIn::ok('A note.')], [self::MODEL]);
        $dir = $this->builder->repo('huge');
        $id = $this->add($dir);
        $this->save($server, self::MODEL)->assertStatus(200);
        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->describeAndWork();
        $this->assertSame('git', $this->location($id)->note_base_kind, 'premise: a git starting point');

        // The repository becomes a plain directory of 4,000 files, each at
        // the end of six directories of its own, every name 250 bytes,
        // all but the first random: nothing in the listing compresses.
        $this->removeTree($dir.'/.git');
        $paths = [];
        for ($i = 0; $i < 4000; $i++) {
            $parts = [];
            for ($level = 0; $level < 7; $level++) {
                $parts[] = self::randomName(250);
            }
            $path = implode('/', $parts);
            mkdir($dir.'/'.dirname($path), 0700, true);
            touch($dir.'/'.$path);
            $paths[] = $path;
        }
        $this->assertSame([], array_values(array_filter($paths, SecretPatterns::matches(...))), 'premise: no name is a secret pattern');
        $this->assertGreaterThan(
            NoteListingCodec::MAX_ENCODED_BYTES,
            intdiv(strlen((string) gzdeflate(implode("\n", $paths))) + 2, 3) * 4,
            'premise: the names alone encode above 8 MiB'
        );

        $at = $this->start->copy()->addMinutes(16);
        $this->scanAt($at);

        $project = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $location = $this->location($id);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($location->last_checked_at)->toDateTimeString(), "the scan's write is committed");
        $this->assertSame('plain', $project->kind, 'the facts are updated');
        $this->assertSame(4001, (int) $project->file_count, 'the facts are updated');
        $this->assertSame($at->toDateTimeString(), Carbon::parse($location->last_success_at)->toDateTimeString(), 'the check succeeded');
        $this->assertSame('plain', $location->note_base_kind, 'a plain starting point');
        $this->assertNotNull($location->note_base_fingerprint);
        $this->assertSame($location->note_base_fingerprint, $location->note_seen_fingerprint, 'nothing owed');
        $this->assertNull($location->note_owed_since);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($location->note_base_at)->toDateTimeString());
        $this->assertNull($this->listing($id), 'no listing is stored');

        // A change: the next attempt finds no listing to compare with and
        // starts over from the current state, without a request.
        file_put_contents($dir.'/added.txt', "added\n");
        $this->scanAt($this->start->copy()->addMinutes(32), $id);
        $owed = $this->location($id);
        $this->assertNotNull($owed->note_owed_since, 'premise: the change is owed a note');
        $requestsBefore = count($s->requests());
        Carbon::setTestNow($this->start->copy()->addMinutes(33));

        $this->describeAndWork();

        $after = $this->location($id);
        $this->assertCount($requestsBefore, $s->requests(), 'no request');
        $this->assertSame(0, DB::table('project_portfolio_change_notes')->count(), 'no note');
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->where('work', 'note')->count(), 'not counted');
        $this->assertSame($owed->note_seen_fingerprint, $after->note_base_fingerprint, 'the starting point is the current state');
        $this->assertSame($after->note_base_fingerprint, $after->note_seen_fingerprint);
        $this->assertNull($after->note_owed_since, 'nothing owed');
        $this->assertNull($after->note_failed_at, 'nothing failed');
        $this->assertNull($after->note_attempt_id);
        $this->assertNull($this->listing($id), 'still no listing');
    }

    #[Test]
    public function a_listing_write_the_database_refuses_is_logged_and_the_scans_write_commits(): void
    {
        $this->assertReady();
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });

        $dir = $this->builder->repo('refused');
        $id = $this->add($dir);
        $this->assertSame('git', $this->location($id)->note_base_kind, 'premise: a git starting point');

        // Not a deadlock: the database refuses every listing row.
        DB::unprepared('CREATE TRIGGER '.self::TRIGGER.' BEFORE INSERT ON project_portfolio_note_listings '
            ."FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'listing refused at secret-host'");

        $this->removeTree($dir.'/.git');
        file_put_contents($dir.'/added.txt', "added\n");
        $at = $this->start->copy()->addMinutes(16);
        $this->scanAt($at);

        $project = DB::table('project_portfolio_projects')->where('id', $id)->first();
        $location = $this->location($id);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($location->last_checked_at)->toDateTimeString(), "the scan's write is committed");
        $this->assertSame('plain', $project->kind, 'the facts are committed');
        $this->assertSame(2, (int) $project->file_count, 'the facts are committed');
        $this->assertSame($at->toDateTimeString(), Carbon::parse($location->last_success_at)->toDateTimeString(), 'the check is committed');
        $this->assertSame('plain', $location->note_base_kind, 'the starting point is committed');
        $this->assertSame($location->note_base_fingerprint, $location->note_seen_fingerprint);
        $this->assertNull($this->listing($id), 'no listing');

        $ours = array_values(array_filter(
            $logged,
            static fn (array $entry): bool => str_starts_with($entry['message'], 'project-portfolio:'),
        ));
        $this->assertCount(1, $ours, 'one log line');
        $this->assertSame('warning', $ours[0]['level']);
        $this->assertSame(['exception' => QueryException::class], $ours[0]['context'], 'logged by its class name only');
        $this->assertStringNotContainsString('secret-host', json_encode($ours[0]), "nothing of the database's message");
    }

    // ------------------------------------------------------------------

    /**
     * A plain project with a README added and described by $s, then
     * $between, then a file added and seen by the scan 16 minutes on: a
     * note is owed.
     */
    private function changedPlainProject(ModelStandIn $s, string $model, ?callable $between = null): string
    {
        $dir = $this->builder->plainDir('length-'.Str::lower(Str::random(6)));
        file_put_contents($dir.'/README.md', "A project on strict MariaDB.\n");
        $id = $this->add($dir);
        $this->save($s->server(), $model)->assertStatus(200);
        Carbon::setTestNow($this->start->copy()->addMinute());
        $this->describeAndWork();
        $this->assertNotNull(DB::table('project_portfolio_projects')->where('id', $id)->value('description'), 'premise: described');

        if ($between !== null) {
            $between();
        }
        file_put_contents($dir.'/added.txt', "added\n");
        $this->scanAt($this->start->copy()->addMinutes(16), $id);
        $this->assertNotNull($this->location($id)->note_owed_since, 'premise: a note is owed');

        return $id;
    }

    /**
     * A started stand-in registered as S with $models, answering $answers.
     *
     * @return array{0: ModelStandIn, 1: Server}
     */
    private function standIn(array $answers, array $models): array
    {
        $standIn = ModelStandIn::start();
        $this->standIns[] = $standIn;
        $server = $standIn->register('S', $models);
        $standIn->script(...$answers);

        return [$standIn, $server];
    }

    /** @return list<array<string, mixed>> the change-note requests $standIn received */
    private function noteRequests(ModelStandIn $standIn): array
    {
        return array_values(array_filter(
            $standIn->requests(),
            static fn (array $request): bool => str_starts_with((string) ($request['messages'][0]['content'] ?? ''), self::NOTE_INSTRUCTIONS_START),
        ));
    }

    private function save(Server $server, string $model): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->putJson('/api/clarion-app/project-portfolio/settings/analysis-model', [
            'server_id' => (string) $server->id,
            'model'     => $model,
        ]);
    }

    /** Add $dir over HTTP and run its queued first check. */
    private function add(string $dir): string
    {
        $response = $this->actingAs($this->user)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
        $response->assertStatus(201, (string) $response->getContent());
        $this->workQueueOnce();
        $id = (string) $response->json('id');
        $this->assertNotNull($this->location($id)->last_success_at, 'premise: the first check succeeded');

        return $id;
    }

    /** Move the clock to $at and run one `project-portfolio:scan`, which must check $ids. */
    private function scanAt(Carbon $at, string ...$ids): void
    {
        Carbon::setTestNow($at);
        $this->assertSame(0, Artisan::call('project-portfolio:scan'));
        foreach ($ids as $id) {
            $this->assertSame($at->toDateTimeString(), Carbon::parse($this->location($id)->last_checked_at)->toDateTimeString(), "premise: the sweep checked {$id}");
        }
    }

    private function sweep(): string
    {
        $this->assertSame(0, Artisan::call('project-portfolio:describe'));

        return trim(Artisan::output());
    }

    /** One describe sweep (it must start a run), then the queue worked until empty. */
    private function describeAndWork(): void
    {
        $this->assertSame('queued', $this->sweep(), 'the sweep starts a run');

        for ($jobs = 0; DB::table('jobs')->count() > 0; $jobs++) {
            $this->assertLessThan(40, $jobs, 'the queue drains');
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

    private function location(string $id): object
    {
        $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
        $this->assertNotNull($row, "a location row for {$id}");

        return $row;
    }

    private function listing(string $id): ?object
    {
        return DB::table('project_portfolio_note_listings')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
    }

    private function onlyNote(string $id): object
    {
        $notes = DB::table('project_portfolio_change_notes')->where('project_id', $id)->get();
        $this->assertCount(1, $notes, "one note for {$id}");

        return $notes[0];
    }

    /**
     * The files of $dir named in $paths, with size and mtime, sorted by path bytes.
     *
     * @param list<string> $paths
     * @return list<array{path: string, size: int, mtime: int}>
     */
    private static function filesOf(string $dir, array $paths): array
    {
        clearstatcache();
        $files = [];
        foreach ($paths as $path) {
            $stat = lstat($dir.'/'.$path);
            $files[] = ['path' => $path, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * A $length-byte file name: "n" and then random bytes with no NUL,
     * slash, dot, newline or backslash. The fixed first byte and the
     * missing dot and backslash keep every name clear of the scan's secret
     * patterns (an "id_" or "credentials" prefix, any case, would leave the
     * file out of the listing, and the post-filter splits names on a
     * backslash), so the file count does not depend on chance.
     */
    private static function randomName(int $length): string
    {
        return 'n'.strtr(random_bytes($length - 1), "\0/.\n\\", 'abcde');
    }

    private function removeTree(string $path): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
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
            'name'     => 'Note Length User',
            'email'    => 'note-length-'.$id.'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }
}
