<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;
use Tests\Support\QuietNotes;

/**
 * The project resource's three new keys, shaped exactly as the contract
 * says (`description` an object of text, time and model, or null;
 * `summary_pending`; `summary_pending_reason` with a code and message, and
 * `eligible_at` only for "once a day"), and `GET /projects` meta's
 * `analysis_model` in each of its four states.
 */
class DescriptionResourceTest extends TestCase
{
    use QuietNotes;
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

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
    public function an_undescribed_pending_project_has_a_null_description_and_a_reason_without_eligible_at(): void
    {
        $id = $this->addAndCheck($this->readmeProject('finch'));

        $shown = $this->shownProject($id);

        $this->assertArrayHasKey('description', $shown);
        $this->assertNull($shown['description']);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'no_model', 'message' => self::reasonSentences()['no_model']], $shown['summary_pending_reason']);
    }

    #[Test]
    public function a_described_project_has_text_time_and_model_and_no_reason(): void
    {
        $id = $this->addAndCheck($this->readmeProject('finch'));
        $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);
        $at = Carbon::now('UTC')->addMinute()->startOfSecond();
        Carbon::setTestNow($at);
        $this->assertSame('queued', $this->describeAndWork());

        $shown = $this->shownProject($id);

        $this->assertSame(['text', 'produced_at', 'model'], array_keys($shown['description'] ?? []));
        $this->assertSame('A finch tool.', $shown['description']['text']);
        $this->assertSame('model-one', $shown['description']['model']);
        $this->assertTrue($at->equalTo(Carbon::parse($shown['description']['produced_at'])));
        $this->assertFalse($shown['summary_pending']);
        $this->assertArrayHasKey('summary_pending_reason', $shown);
        $this->assertNull($shown['summary_pending_reason']);
    }

    #[Test]
    public function only_once_an_hour_carries_eligible_at(): void
    {
        $dir = $this->readmeProject('finch');
        $id = $this->addAndCheck($dir);
        $this->chosenStandIn();
        $at = Carbon::now('UTC')->addMinute()->startOfSecond();
        Carbon::setTestNow($at);
        $this->assertSame('queued', $this->describeAndWork());
        file_put_contents($dir.'/README.md', "The finch tool, changed.\n");
        $this->scanAt($at->copy()->addMinutes(20), $id);
        $this->settleNoteStartingPoints();

        $reason = $this->shownProject($id)['summary_pending_reason'];

        $this->assertSame(['code', 'message', 'eligible_at'], array_keys($reason ?? []));
        $this->assertSame('once_an_hour', $reason['code']);
        $this->assertTrue($at->copy()->addHour()->equalTo(Carbon::parse($reason['eligible_at'])));
    }

    #[Test]
    public function meta_names_the_analysis_model_state_in_each_of_its_four_states(): void
    {
        $user = $this->makeUser();
        $this->assertSame('unset', $this->analysisModelMeta($user), 'no setting');

        [, $server] = $this->chosenStandIn();
        $this->assertSame('set', $this->analysisModelMeta($user));

        $server->delete();
        $this->assertSame('server_gone', $this->analysisModelMeta($user), 'the chosen server was deleted');

        $this->app->offsetUnset(OneShotModelRequests::class);
        $this->assertSame('unavailable', $this->analysisModelMeta($user), 'the assistant cannot make requests here');
    }

    // ------------------------------------------------------------------

    private function readmeProject(string $name): string
    {
        $dir = $this->fixtures->plainDir($name);
        file_put_contents($dir.'/README.md', "The {$name} project.\n");

        return $dir;
    }

    private function analysisModelMeta(User $user): ?string
    {
        $meta = $this->listedProjects($user)['meta'] ?? [];
        $this->assertArrayHasKey('analysis_model', $meta);

        return $meta['analysis_model'];
    }
}
