<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\LlmClient\Models\Server;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * What causes a new description: only a change of the README or a
 * manifest, and at most once an hour. Commits, branch switches, uncommitted
 * work and new top-level files cause no request; a README change more than
 * an hour after the last description replaces it; one within the hour
 * waits, shown as pending "once an hour" with the time it becomes eligible;
 * choosing another model describes nothing again. Each step runs the real
 * scan, the describe sweep and the queue.
 */
class DescriptionChangeTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    private string $dir;

    private string $id;

    private ModelStandIn $s;

    private Carbon $describedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function commits_branch_switches_uncommitted_work_and_new_top_level_files_cause_no_request(): void
    {
        $this->described();

        file_put_contents($this->dir.'/src/main.php', '<?php // changed');
        $this->fixtures->commit($this->dir, 'A new commit');
        $this->fixtures->branch($this->dir, 'feature');
        $this->fixtures->checkout($this->dir, 'feature');
        file_put_contents($this->dir.'/src/main.php', '<?php // uncommitted');
        file_put_contents($this->dir.'/NOTES.txt', 'a new top-level file');

        // Past the once-a-day window, so only the change rule can hold it back.
        $this->scanAt($this->describedAt->copy()->addHours(25), $this->id);
        $this->settleNoteStartingPoints();
        $this->assertSame('feature', $this->projectRow($this->id)['git_branch'], 'premise: the scan saw the branch switch');

        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(1, $this->s->requests(), 'no new request');
        $shown = $this->shownProject($this->id);
        $this->assertSame('First description.', $shown['description']['text']);
        $this->assertFalse($shown['summary_pending']);
    }

    #[Test]
    public function a_readme_change_more_than_24_hours_later_replaces_the_description(): void
    {
        $this->described();

        file_put_contents($this->dir.'/README.md', "The finch tool, now with a spectrogram view.\n");
        $later = $this->describedAt->copy()->addHours(25);
        $this->scanAt($later, $this->id);
        $this->settleNoteStartingPoints();
        $this->assertTrue($this->shownProject($this->id)['summary_pending'], 'pending after the README change');

        $this->assertSame('queued', $this->describeAndWork());

        $requests = $this->s->requests();
        $this->assertCount(2, $requests, 'one new request');
        $this->assertStringContainsString('now with a spectrogram view', self::requestText($requests[1]), 'the new README is sent');
        $shown = $this->shownProject($this->id);
        $this->assertSame('Second description.', $shown['description']['text'], 'the description is replaced');
        $this->assertTrue($later->equalTo(Carbon::parse($shown['description']['produced_at'])));
        $this->assertFalse($shown['summary_pending']);
    }

    #[Test]
    public function a_readme_change_within_the_hour_waits_for_the_hour_and_says_when(): void
    {
        $this->described();

        file_put_contents($this->dir.'/README.md', "The finch tool, renamed.\n");
        $this->scanAt($this->describedAt->copy()->addMinutes(20), $this->id);
        $this->settleNoteStartingPoints();

        $this->assertSame('nothing', $this->describeAndWork(), 'not eligible yet');
        $this->assertCount(1, $this->s->requests(), 'no request within the hour');

        $shown = $this->shownProject($this->id);
        $this->assertSame('First description.', $shown['description']['text']);
        $this->assertTrue($shown['summary_pending']);
        $reason = $shown['summary_pending_reason'];
        $this->assertSame(['code', 'message', 'eligible_at'], array_keys($reason));
        $this->assertSame('once_an_hour', $reason['code']);
        $this->assertSame(self::reasonSentences()['once_an_hour'], $reason['message']);
        $this->assertTrue($this->describedAt->copy()->addHour()->equalTo(Carbon::parse($reason['eligible_at'])), 'eligible an hour after the last description');

        $this->scanAt($this->describedAt->copy()->addHour(), $this->id);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(2, $this->s->requests(), 'one request once the hour has passed');
        $this->assertSame('Second description.', $this->shownProject($this->id)['description']['text']);
    }

    #[Test]
    public function choosing_another_model_does_not_describe_again(): void
    {
        $server = $this->described();

        $this->chooseModel($server, 'model-two');
        $this->scanAt($this->describedAt->copy()->addHours(25), $this->id);

        $this->assertSame('nothing', $this->describeAndWork());
        $this->assertCount(1, $this->s->requests(), 'no request after a model change');
        $shown = $this->shownProject($this->id);
        $this->assertSame('model-one', $shown['description']['model'], 'the description keeps the model it was written by');
        $this->assertFalse($shown['summary_pending']);
    }

    // ------------------------------------------------------------------

    /** A git project with a README and a manifest, checked and described once (at describedAt). */
    private function described(): Server
    {
        $this->dir = $this->fixtures->gitRepo('finch', 'README.md', "The finch tool.\n");
        file_put_contents($this->dir.'/composer.json', '{"name":"acme/finch"}');
        mkdir($this->dir.'/src');
        file_put_contents($this->dir.'/src/main.php', '<?php');
        $this->fixtures->commit($this->dir, 'Add the source');
        $this->id = $this->addAndCheck($this->dir);

        [$this->s, $server] = $this->chosenStandIn([ModelStandIn::ok('First description.'), ModelStandIn::ok('Second description.')]);

        $this->describedAt = Carbon::now('UTC')->addMinute()->startOfSecond();
        Carbon::setTestNow($this->describedAt);
        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $this->s->requests(), 'premise: the project was described once');
        $this->assertSame('First description.', $this->shownProject($this->id)['description']['text'] ?? null, 'premise: described');

        return $server;
    }
}
