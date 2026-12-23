<?php

namespace Tests\Feature\Upgrade;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Notes\NoteWriter;
use ClarionApp\ProjectPortfolio\Portfolio\ProjectAdder;
use ClarionApp\ProjectPortfolio\Pull\PullClaims;
use ClarionApp\ProjectPortfolio\Pull\PullDispatcher;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\GitRepoBuilder;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\NoteJourney;
use Tests\Support\ProjectFixtures;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * The ids this package makes itself, rather than leaving to the framework,
 * are unchanged by a framework upgrade.
 *
 * Name-based ids (location keys, change-note ids) equal the values the
 * Laravel 11 line derived, captured in package-ids.json. Random ids, read
 * where their public entry points put them (the project record, the scan
 * claim, the pull token and attempt, the describe run, attempt and token,
 * the model test), are version 4 UUIDs with the RFC 4122 variant and no
 * time in their first 48 bits, and do not repeat. A change note's id is
 * the name-based id of the attempt that wrote it.
 *
 * It needs the application (routes, queue, commands), so it lives with the
 * feature tests.
 */
class PackageDrawnIdsTest extends TestCase
{
    use ScanChecks;
    use NoteJourney;
    use PullJourney;

    /** Ids drawn in a loop where a loop is cheap, and journeys made where it is not. */
    private const LOOP_DRAWS = 200;

    private const JOURNEYS = 20;

    private ?ProjectFixtures $fixtures = null;

    private ?GitRepoBuilder $git = null;

    private ?PullRepoBuilder $repos = null;

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->repos?->cleanup();
        $this->git?->cleanup();
        $this->fixtures?->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function location_keys_and_change_note_ids_equal_the_values_laravel_11_derived(): void
    {
        $fixture = UpgradeFixtures::load('package-ids.json');
        $this->assertCount(3, $fixture['location_keys'], 'premise: three location keys captured');
        $this->assertCount(3, $fixture['note_ids'], 'premise: three note ids captured');
        $this->assertSame(4000, strlen($fixture['location_keys'][2]['real_path']), 'premise: one captured path is 4 000 bytes');
        $this->assertNotSame(strlen($fixture['location_keys'][1]['real_path']), mb_strlen($fixture['location_keys'][1]['real_path']), 'premise: one captured path has multibyte characters');

        foreach ($fixture['location_keys'] as $i => $pair) {
            $this->assertSame($pair['key'], LocationKey::for($pair['node_id'], $pair['real_path']), "location key {$i} is the one Laravel 11 derived");
        }
        foreach ($fixture['note_ids'] as $i => $pair) {
            $this->assertSame($pair['note_id'], NoteWriter::noteId($pair['attempt_id']), "change-note id {$i} is the one Laravel 11 derived");
        }
    }

    #[Test]
    public function project_ids_given_by_the_adder_are_random_version_4_ids(): void
    {
        $user = $this->makeUser();
        $ids = [];
        for ($i = 0; $i < self::LOOP_DRAWS; $i++) {
            $ids[] = ProjectAdder::add(self::NODE_A, (string) $user->id, '/srv/pp-drawn-ids/project-'.$i)->id;
        }

        $stored = DB::table('project_portfolio_projects')->pluck('id')->all();
        $this->assertEqualsCanonicalizing($ids, $stored, 'premise: the ids answered are the ids stored');
        $this->assertRandomIds('project id', $ids);
    }

    #[Test]
    public function scan_claim_tokens_are_random_version_4_ids(): void
    {
        $projectId = $this->addedPlainProject();
        $tokens = $this->observe('project_portfolio_locations', $projectId, 'claim_token');

        $this->runScan();

        $this->assertNotNull($this->locationRow($projectId)['last_checked_at'], 'premise: the sweep checked the project');
        $this->assertCount(1, $tokens->values, 'the sweep\'s claim wrote one token');
        $this->assertNull($this->locationRow($projectId)['claim_token'], 'premise: the claim was released');
        $tokens->armed = false;
        $this->assertRandomIds('scan claim token from the sweep', $tokens->values);

        $drawn = [];
        for ($i = 0; $i < self::LOOP_DRAWS; $i++) {
            $token = ScanClaims::claim(self::NODE_A, $projectId);
            $this->assertNotNull($token, 'premise: the claim is won');
            $this->assertSame($token, $this->locationRow($projectId)['claim_token'], 'premise: the token is the one stored');
            $drawn[] = $token;
            ScanClaims::release(self::NODE_A, $projectId, $token);
        }
        $this->assertRandomIds('scan claim token', $drawn);
    }

    #[Test]
    public function pull_tokens_and_pull_attempt_ids_are_random_version_4_ids(): void
    {
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        $dir = $this->repos->clone($this->repos->bareRemote());
        $projectId = $this->addPullRepo($this->repos, $dir);

        $this->queueFirstPull();
        $queuedToken = $this->locationRow($projectId)['pull_queued_token'];
        $this->assertNotNull($queuedToken, 'premise: the sweep queued a pull with a token');
        $attempts = $this->observe('project_portfolio_locations', $projectId, 'pull_attempt_id');
        $this->workUntilEmpty();
        $attempts->armed = false;
        $this->assertNoFailedJobs();
        $this->assertSame('up_to_date', $this->locationRow($projectId)['pull_result'], 'premise: the pull ran');
        $this->assertCount(1, $attempts->values, 'the pull\'s claim wrote one attempt id (pull_attempt_id)');
        $this->assertRandomIds('pull token from the sweep', [$queuedToken]);
        $this->assertRandomIds('pull attempt id from the pull', $attempts->values);

        $tokens = [];
        $attemptIds = [];
        for ($i = 0; $i < self::LOOP_DRAWS; $i++) {
            $this->assertTrue(PullDispatcher::queue(self::NODE_A, $projectId), 'premise: the pull is queued');
            $token = (string) $this->locationRow($projectId)['pull_queued_token'];
            $attempt = PullClaims::claim(self::NODE_A, $projectId, $token);
            $this->assertNotNull($attempt, 'premise: the claim is won');
            $this->assertSame($attempt, $this->locationRow($projectId)['pull_attempt_id'], 'premise: the attempt id is the one stored');
            $tokens[] = $token;
            $attemptIds[] = $attempt;
            PullClaims::release(self::NODE_A, $projectId, $attempt);
        }
        $this->assertRandomIds('pull token', $tokens);
        $this->assertRandomIds('pull attempt id', $attemptIds);
    }

    #[Test]
    public function describe_run_ids_queued_tokens_and_attempt_ids_are_random_version_4_ids(): void
    {
        $this->chosenStandIn();
        $runIds = [];
        $tokens = [];

        for ($i = 0; $i < self::JOURNEYS; $i++) {
            $this->addedPlainProject('described-'.$i, check: true);
            Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
            $this->assertSame('queued', $this->describe(), "premise: run {$i} starts");
            $runIds[] = (string) $this->lane()['run_id'];
            $worked = 0;
            while (DB::table('jobs')->count() > 0) {
                $this->assertLessThan(10, ++$worked, 'premise: the run ends');
                $token = $this->lane()['queued_token'];
                if ($token !== null) {
                    $tokens[] = (string) $token;
                }
                $this->workQueueOnce();
            }
        }
        $this->assertNoFailedJobs();

        $attemptIds = DB::table('project_portfolio_description_requests')->pluck('attempt_id')->map(fn ($id) => (string) $id)->all();
        $this->assertCount(self::JOURNEYS, $attemptIds, 'premise: one request counted per run');
        $this->assertSame(self::JOURNEYS, DB::table('project_portfolio_projects')->whereNotNull('description')->count(), 'premise: every project was described');
        $this->assertGreaterThanOrEqual(self::JOURNEYS, count($tokens), 'premise: every run queued at least one token');

        $this->assertRandomIds('describe run id', $runIds);
        $this->assertRandomIds('describe queued token', $tokens);
        $this->assertRandomIds('describe attempt id', $attemptIds);
    }

    #[Test]
    public function model_test_ids_and_tokens_are_random_version_4_ids(): void
    {
        [, $server] = $this->chosenStandIn();
        $ids = [];
        $tokens = [];
        for ($i = 0; $i < self::JOURNEYS; $i++) {
            $user = $this->makeUser();
            $response = $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
                'server_id' => (string) $server->id,
                'model'     => 'model-one',
            ]);
            $response->assertStatus(202);
            $row = DB::table('project_portfolio_model_tests')->where('user_id', (string) $user->id)->first();
            $this->assertNotNull($row, 'premise: the test is stored');
            $this->assertSame($response->json('id'), (string) $row->id, 'premise: the answered id is the row\'s');
            $ids[] = (string) $row->id;
            $tokens[] = (string) $row->token;
        }

        $this->assertRandomIds('model test id', $ids);
        $this->assertRandomIds('model test token', $tokens);
    }

    #[Test]
    public function a_change_notes_id_is_the_name_based_id_of_the_attempt_that_wrote_it(): void
    {
        $this->git = new GitRepoBuilder();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        [$standIn] = $this->chosenStandIn([ModelStandIn::ok('A tool.'), ModelStandIn::ok('A parser was added.')]);
        $dir = $this->git->repo('noted', 'README.md', "A tool.\n");
        $projectId = $this->addRepo($this->git, $dir);
        $this->describedFirst($projectId, $standIn);

        $this->git->commit($dir, 'Add the parser', ['src/parser.php' => "<?php\n"]);
        $this->scanAt(Carbon::now('UTC')->addMinutes(15)->startOfSecond(), $projectId);
        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $this->assertSame('queued', $this->describe(), 'premise: the change starts a run');
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();

        $notes = $this->notesOf($projectId);
        $this->assertCount(1, $notes, 'premise: one note written');
        $attempts = DB::table('project_portfolio_description_requests')->where('work', 'note')->pluck('attempt_id')->all();
        $this->assertCount(1, $attempts, 'premise: one note request counted');

        $this->assertSame(NoteWriter::noteId((string) $attempts[0]), (string) $notes[0]['id'], 'the note\'s id is derived from its attempt');
        $this->assertSame(5, UuidShape::versionNibble((string) $notes[0]['id']), 'a name-based (version 5) id');
    }

    /**
     * A plain directory with a README, added over HTTP as a fresh user.
     * The queued first check is run when $check, and left queued otherwise.
     */
    private function addedPlainProject(string $name = 'drawn', bool $check = false): string
    {
        $this->fixtures ??= new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "# {$name}\n");

        return $check ? $this->addAndCheck($dir) : $this->add($dir);
    }

    /**
     * Every distinct non-null value that $column of this node's row of
     * $projectId in $table takes, read after each query while `armed`.
     */
    private function observe(string $table, string $projectId, string $column): \stdClass
    {
        $state = new \stdClass();
        $state->armed = true;
        $state->busy = false;
        $state->values = [];

        DB::listen(static function () use ($state, $table, $projectId, $column): void {
            if (! $state->armed || $state->busy) {
                return;
            }
            $state->busy = true;
            try {
                $value = DB::table($table)
                    ->where('node_id', self::NODE_A)
                    ->where('project_id', $projectId)
                    ->value($column);
                if ($value !== null && ! in_array((string) $value, $state->values, true)) {
                    $state->values[] = (string) $value;
                }
            } finally {
                $state->busy = false;
            }
        });

        return $state;
    }

    /**
     * Each id is a version 4 UUID with the RFC 4122 variant; none carries a
     * time near now in its first 48 bits, except that one of 20 or more may
     * (a random id does with a chance of about 2^-20); none repeats.
     *
     * @param list<string> $ids
     */
    private function assertRandomIds(string $kind, array $ids): void
    {
        $this->assertNotSame([], $ids, "premise: some {$kind}s were drawn");
        $now = microtime(true);
        $timed = [];
        foreach ($ids as $id) {
            $this->assertTrue(Str::isUuid($id), "{$kind} {$id} is a UUID");
            $this->assertSame(4, UuidShape::versionNibble($id), "{$kind} {$id} is version 4");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$kind} {$id} has the RFC 4122 variant");
            if (! UuidShape::hasNoTimePrefix($id, $now)) {
                $timed[] = $id;
            }
        }
        $allowed = count($ids) >= 20 ? 1 : 0;
        $this->assertLessThanOrEqual($allowed, count($timed), sprintf('a %s carries no time in its first 48 bits; %d of %d do, the first: %s', $kind, count($timed), count($ids), implode(', ', array_slice($timed, 0, 3))));
        $this->assertCount(count($ids), array_unique($ids), "no {$kind} repeats");
    }
}
