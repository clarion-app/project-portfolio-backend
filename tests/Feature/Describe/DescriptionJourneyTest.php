<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Describe\DescriptionPrompt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The first description, end to end: a project added and checked through
 * the real path, the analysis model saved over HTTP, the describe sweep,
 * the job through the database queue and llm-client's real request to a
 * stand-in. Exactly one request reaches the chosen server and model, with
 * the allowed material only (never a secret or ignored file, a path, the
 * project's name or a computed fact); the description is shown by both
 * project endpoints with its model and time, and the usage is recorded for
 * the project's owner. Projects added while no model was chosen are
 * described once one is.
 */
class DescriptionJourneyTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private const README_TEXT = 'Zephyr catalogues field recordings of birdsong. README-WORDS-5d2a';

    private const COMPOSER_MARKER = 'COMPOSER-DESCRIPTION-81c3';

    private const SUBJECT = 'Add the spectrogram parser';

    private const ENV_TOKEN = 'ENV-TOKEN-0f9e44';

    private const IGNORED_TOKEN = 'IGNORED-TOKEN-a7b210';

    private const KEY_TOKEN = 'KEY-TOKEN-36c5d1';

    private const OUTSIDE_TOKEN = 'OUTSIDE-TOKEN-e48b97';

    private const ANSWER = 'A catalogue of birdsong field recordings, apparently in early development.';

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root().'/allowed');
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_project_gets_one_description_written_from_its_allowed_material_only(): void
    {
        $outside = $this->fixtures->plainDir('outside');
        file_put_contents($outside.'/notes.md', 'Outside notes '.self::OUTSIDE_TOKEN);

        mkdir($this->fixtures->root().'/allowed', 0700, true);
        $dir = $this->fixtures->gitRepo('allowed/zebra-finch-tool', '.gitignore', "ignored.txt\n");
        file_put_contents($dir.'/README.md', self::README_TEXT."\n");
        file_put_contents($dir.'/composer.json', '{"name":"acme/finch","description":"'.self::COMPOSER_MARKER.'"}');
        mkdir($dir.'/src');
        file_put_contents($dir.'/src/Parser.php', '<?php // parser');
        $this->fixtures->commit($dir, self::SUBJECT);
        file_put_contents($dir.'/.env', 'APP_KEY='.self::ENV_TOKEN);
        file_put_contents($dir.'/ignored.txt', self::IGNORED_TOKEN);
        file_put_contents($dir.'/id_rsa', self::KEY_TOKEN);
        $this->fixtures->symlink($dir, 'README.rst', $outside.'/notes.md');

        $owner = $this->makeUser();
        $id = $this->addAndCheck($dir, $owner);
        $record = $this->projectRow($id);

        $decoy = $this->standIn();
        $decoy->register('Decoy D', ['decoy-model']);
        $decoy->assignToEveryRole((string) $owner->id);
        [$s, $server] = $this->chosenStandIn([ModelStandIn::ok(self::ANSWER)], 'model-m', ['model-m', 'model-n']);

        $at = Carbon::now('UTC')->addMinute()->startOfSecond();
        Carbon::setTestNow($at);
        $this->assertSame('queued', $this->describe(), 'the sweep starts a run');
        $this->assertSame([], $s->requests(), 'the sweep itself sends nothing');
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();

        $requests = $s->requests();
        $this->assertCount(1, $requests, 'exactly one request to the chosen server');
        $this->assertSame('model-m', $requests[0]['model'], 'for the chosen model');
        $this->assertFalse($requests[0]['has_tools'], 'no tools');
        $this->assertSame('system', $requests[0]['messages'][0]['role'] ?? null);
        $this->assertSame(DescriptionPrompt::INSTRUCTIONS, $requests[0]['messages'][0]['content'] ?? null, 'the fixed instructions');
        $this->assertSame([], $decoy->requests(), 'the decoy assigned to every role is never contacted');

        $text = self::requestText($requests[0]);
        foreach ([self::README_TEXT, self::COMPOSER_MARKER, self::SUBJECT, '.gitignore', 'README.md', 'composer.json', 'src/'] as $sent) {
            $this->assertStringContainsString($sent, $text, "the request carries {$sent}");
        }
        foreach ([self::ENV_TOKEN, self::IGNORED_TOKEN, self::KEY_TOKEN, self::OUTSIDE_TOKEN, '.env', 'ignored.txt', 'id_rsa', 'README.rst'] as $withheld) {
            $this->assertStringNotContainsString($withheld, $text, "the request never carries {$withheld}");
        }
        foreach ([$dir, $this->fixtures->root(), 'zebra-finch-tool', $id, (string) $owner->id, self::NODE_A] as $withheld) {
            $this->assertStringNotContainsString($withheld, $text, 'no path, project name or id');
        }
        $this->assertNotNull($record['git_last_commit_at'], 'premise: the check computed facts');
        foreach ([$record['git_last_commit_at'], Carbon::parse($record['git_last_commit_at'])->toIso8601String(), 'file_count', 'commits_7d'] as $fact) {
            $this->assertStringNotContainsString((string) $fact, $text, 'no computed fact');
        }

        $shown = $this->shownProject($id);
        $this->assertSame(['text' => self::ANSWER, 'produced_at' => $shown['description']['produced_at'] ?? null, 'model' => 'model-m'], $shown['description'] ?? null);
        $this->assertTrue($at->equalTo(Carbon::parse($shown['description']['produced_at'])), 'produced when the job recorded it');
        $this->assertFalse($shown['summary_pending']);
        $this->assertNull($shown['summary_pending_reason']);

        $listed = collect($this->listedProjects($owner)['data'])->firstWhere('id', $id);
        $this->assertSame($shown['description'], $listed['description'] ?? null, 'the list shows the same description');
        $this->assertFalse($listed['summary_pending']);

        $usage = DB::table('usage_records')->get();
        $this->assertCount(1, $usage, 'one usage record');
        $this->assertSame((string) $owner->id, (string) $usage[0]->user_id, 'for the project\'s owner');
        $this->assertSame('project-portfolio', $usage[0]->source);
        $this->assertSame((string) $server->id, (string) $usage[0]->server_id);
        $this->assertSame('S', $usage[0]->server_name);
        $this->assertSame('model-m', $usage[0]->model);
        $this->assertNull($usage[0]->conversation_id, 'no conversation');

        Carbon::setTestNow($at->copy()->addMinutes(2));
        $this->assertSame('nothing', $this->describeAndWork(), 'a described project is not described again');
        $this->assertCount(1, $s->requests());
    }

    #[Test]
    public function projects_added_while_no_model_was_chosen_are_described_after_their_next_scan(): void
    {
        mkdir($this->fixtures->root().'/allowed', 0700, true);
        $owner = $this->makeUser();
        $ids = [];
        foreach (['alpha', 'beta'] as $name) {
            $dir = $this->fixtures->plainDir('allowed/'.$name);
            file_put_contents($dir.'/README.md', "The {$name} project.\n");
            $ids[$name] = $this->addAndCheck($dir, $owner);
        }

        $this->assertSame('no_model', $this->describe(), 'no run without a model');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        foreach ($ids as $id) {
            $shown = $this->shownProject($id);
            $this->assertNull($shown['description']);
            $this->assertTrue($shown['summary_pending'], 'pending while no model is chosen');
            $this->assertSame('no_model', $shown['summary_pending_reason']['code'] ?? null);
        }

        [$s] = $this->chosenStandIn([ModelStandIn::ok('First.'), ModelStandIn::ok('Second.')]);
        $this->scanAt(null, ...array_values($ids));
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertNoFailedJobs();

        $this->assertCount(2, $s->requests(), 'one request per project');
        $texts = [];
        foreach ($ids as $name => $id) {
            $shown = $this->shownProject($id);
            $this->assertNotNull($shown['description'], "{$name} is described");
            $this->assertSame('model-one', $shown['description']['model']);
            $this->assertFalse($shown['summary_pending']);
            $texts[] = $shown['description']['text'];
        }
        $this->assertEqualsCanonicalizing(['First.', 'Second.'], $texts);
        $this->assertSame(2, DB::table('usage_records')->where('user_id', (string) $owner->id)->where('source', 'project-portfolio')->count());
    }
}
