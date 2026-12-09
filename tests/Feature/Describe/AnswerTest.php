<?php

namespace Tests\Feature\Describe;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * The model's answer, as stored and shown: markup and links kept as plain
 * text, reasoning blocks removed, an answer of reasoning only or of no
 * content left undescribed with its fixed sentence, and a long answer cut
 * to 1,000 characters. Each answer comes from a real stand-in through the
 * real describe run.
 */
class AnswerTest extends TestCase
{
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
    public function markup_and_links_are_stored_and_returned_literally(): void
    {
        $answer = '<script>alert(1)</script> [x](javascript:alert(1))';

        [$id, $shown] = $this->describedWith(ModelStandIn::ok($answer));

        $this->assertSame($answer, $shown['description']['text'] ?? null);
        $this->assertSame($answer, $this->projectRow($id)['description']);
    }

    #[Test]
    public function a_reasoning_block_is_removed_and_the_final_text_kept(): void
    {
        [$id, $shown] = $this->describedWith(ModelStandIn::ok("<think>Let me look at the README.\nIt is a tool.</think>A tool for finches."));

        $this->assertSame('A tool for finches.', $shown['description']['text'] ?? null);
        $this->assertSame('A tool for finches.', $this->projectRow($id)['description']);
    }

    #[Test]
    public function an_answer_of_reasoning_only_leaves_the_project_pending_with_our_sentence(): void
    {
        [$id, $shown] = $this->describedWith(ModelStandIn::think('Only thinking, no answer.'));

        $this->assertUndescribed($id, $shown, "The model's answer had no usable text.");
    }

    #[Test]
    public function an_empty_answer_leaves_the_project_pending_with_llm_clients_sentence(): void
    {
        [$id, $shown] = $this->describedWith(ModelStandIn::empty());

        $this->assertUndescribed($id, $shown, "The model server's answer could not be used.");
    }

    #[Test]
    public function a_long_answer_is_cut_to_1000_characters(): void
    {
        [$id, $shown] = $this->describedWith(ModelStandIn::long(3000));

        $text = $shown['description']['text'] ?? '';
        $this->assertSame(1000, mb_strlen($text), 'cut to 1,000 characters');
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'), 'cut on a character boundary');
        $this->assertSame($text, $this->projectRow($id)['description']);
    }

    // ------------------------------------------------------------------

    /**
     * A checked project with a README, described once by a stand-in giving
     * $answer. Returns the project id and the project as shown over HTTP.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function describedWith(array $answer): array
    {
        $dir = $this->fixtures->plainDir('finch');
        file_put_contents($dir.'/README.md', "The finch tool.\n");
        $id = $this->addAndCheck($dir);
        [$s] = $this->chosenStandIn([$answer]);

        $this->assertSame('queued', $this->describeAndWork());
        $this->assertCount(1, $s->requests(), 'premise: one request');
        $this->assertNoFailedJobs();

        return [$id, $this->shownProject($id)];
    }

    /** @param array<string, mixed> $shown */
    private function assertUndescribed(string $id, array $shown, string $sentence): void
    {
        $this->assertNull($shown['description'], 'no description');
        $this->assertNull($this->projectRow($id)['description']);
        $this->assertTrue($shown['summary_pending']);
        $this->assertSame(['code' => 'last_failed', 'message' => $sentence], $shown['summary_pending_reason']);

        $location = $this->locationRow($id);
        $this->assertSame($sentence, $location['describe_reason']);
        $this->assertNotNull($location['describe_failed_at']);
        $this->assertNull($location['describe_attempt_id'], 'the attempt is released');
        $this->assertSame(1, DB::table('project_portfolio_description_requests')->count(), 'the request was sent, so it counts');
    }
}
