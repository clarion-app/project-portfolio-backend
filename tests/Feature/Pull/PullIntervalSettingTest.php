<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A pull interval changed on the Settings screen is in effect by the next
 * pull sweep, as the scan interval is: a project is due no later than the
 * start of its last attempt plus the wait under the interval in effect
 * (the interval, or after failures its back-off), so a shortened interval
 * or a reset never waits out a longer schedule stamped earlier. A
 * lengthened interval applies from each project's next pull. The shown
 * `next_attempt_at` is the same due time.
 *
 * Driven through PUT/DELETE settings/node, the pull sweep and the
 * database queue.
 */
class PullIntervalSettingTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        config([
            'project-portfolio.pull_enabled'          => true,
            'project-portfolio.pull_interval_minutes' => 60,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function a_shortened_pull_interval_is_in_effect_by_the_next_sweep(): void
    {
        $this->saveOnTheScreen('pull_interval_minutes', 240);
        [$id, $pusher] = $this->pulledOnce(241);
        $started = $this->startedAt($id);
        $this->assertSame($started->copy()->addMinutes(240)->toDateTimeString(), $this->nextAt($id), 'premise: the next pull was set 240 minutes on');
        $this->repos->pushCommits($pusher, 1);

        $this->saveOnTheScreen('pull_interval_minutes', 90);
        $this->assertSame($started->copy()->addMinutes(90)->toIso8601String(), $this->shownPull($id)['next_attempt_at'], 'the shown next attempt follows the shortened interval');

        Carbon::setTestNow($started->copy()->addMinutes(89));
        $this->pullSweep();
        $this->assertSame(0, $this->queuedPullJobs(), '89 minutes after the start: not yet due');

        Carbon::setTestNow($started->copy()->addMinutes(90));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), '90 minutes after the start: due under the shortened interval');
        $this->workUntilEmpty();
        $this->assertSame('pulled', $this->pullColumns($id)['pull_result']);
        $this->assertSame($started->copy()->addMinutes(180)->toDateTimeString(), $this->nextAt($id), 'the next pull is 90 minutes after this one started');
    }

    #[Test]
    public function a_reset_after_a_long_saved_interval_returns_to_the_configured_interval_by_the_next_sweep(): void
    {
        $this->saveOnTheScreen('pull_interval_minutes', 525600);
        $id = $this->addClone()[0];
        // The first pull time is spread over the year; this project is asked to pull now.
        $this->postPullNow($id)->assertStatus(202);
        $this->pullAndWork();
        $started = $this->startedAt($id);
        $this->assertSame($started->copy()->addMinutes(525600)->toDateTimeString(), $this->nextAt($id), 'premise: the next pull was set a year on');

        $response = $this->actingAs($this->makeUser())->deleteJson($this->api('/settings/node/pull_interval_minutes'));
        $response->assertStatus(200);
        $this->assertSame(['value' => 60, 'source' => 'configuration', 'min' => 60, 'max' => 525600], $response->json('pull_interval_minutes'));

        Carbon::setTestNow($started->copy()->addMinutes(59));
        $this->pullSweep();
        $this->assertSame(0, $this->queuedPullJobs(), '59 minutes after the start: not yet due');

        Carbon::setTestNow($started->copy()->addMinutes(60));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'an hour after the start: due under the configured interval');
    }

    #[Test]
    public function a_lengthened_pull_interval_applies_from_the_next_pull(): void
    {
        [$id, $pusher] = $this->pulledOnce(61);
        $started = $this->startedAt($id);
        $this->repos->pushCommits($pusher, 1);

        $this->saveOnTheScreen('pull_interval_minutes', 120);
        $this->assertSame($started->copy()->addMinutes(60)->toIso8601String(), $this->shownPull($id)['next_attempt_at'], 'the time already set stays');

        Carbon::setTestNow($started->copy()->addMinutes(60));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'due at the time set by the last pull');
        $this->workUntilEmpty();
        $second = $this->startedAt($id);
        $this->assertSame($second->copy()->addMinutes(120)->toDateTimeString(), $this->nextAt($id), 'from this pull on, 120 minutes');

        Carbon::setTestNow($second->copy()->addMinutes(119));
        $this->pullSweep();
        $this->assertSame(0, $this->queuedPullJobs(), '119 minutes after the second pull: not due');
    }

    #[Test]
    public function a_project_backing_off_waits_its_back_off_under_the_interval_in_effect(): void
    {
        $this->saveOnTheScreen('pull_interval_minutes', 240);
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $this->repos->remoteAddress($dir, 'http://127.0.0.1:'.StandInProcess::freePort().'/repo.git');
        $id = $this->addPullRepo($this->repos, $dir);
        $this->pullSweep();
        $this->pullAfter(241);

        $pull = $this->pullColumns($id);
        $this->assertSame('unreachable', $pull['pull_result'], 'premise: the remote cannot be reached');
        $this->assertSame(1, (int) $pull['pull_failures']);
        $started = $this->startedAt($id);
        $this->assertSame($started->copy()->addMinutes(240)->toDateTimeString(), $this->nextAt($id), 'premise: the first failure waits one interval of 240');

        $this->saveOnTheScreen('pull_interval_minutes', 60);
        $shown = $this->shownPull($id);
        $this->assertSame($started->copy()->addMinutes(60)->toIso8601String(), $shown['next_attempt_at'], 'the first failure now waits one interval of 60');
        $this->assertTrue($shown['backing_off'], 'still backing off until then');

        Carbon::setTestNow($started->copy()->addMinutes(59));
        $this->pullSweep();
        $this->assertSame(0, $this->queuedPullJobs(), 'not before the back-off under the interval in effect');

        Carbon::setTestNow($started->copy()->addMinutes(60));
        $this->pullSweep();
        $this->assertSame(1, $this->queuedPullJobs(), 'due once that back-off is over');
        $this->workUntilEmpty();
        $this->assertSame(2, (int) $this->pullColumns($id)['pull_failures']);
        $this->assertSame($started->copy()->addMinutes(180)->toDateTimeString(), $this->nextAt($id), 'the second failure waits two intervals of 60 from its start');
    }

    // ------------------------------------------------------------------

    /** PUT settings/node/{setting} as a signed-in user; it must be saved. */
    private function saveOnTheScreen(string $setting, mixed $value): void
    {
        $response = $this->actingAs($this->makeUser())->putJson($this->api('/settings/node/'.$setting), ['value' => $value]);
        $response->assertStatus(200);
        $this->assertSame('settings', $response->json($setting.'.source'), "{$setting} is saved");
    }

    /** A clone of a fresh remote, added and checked. Returns [id, pusher, dir]. */
    private function addClone(): array
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);

        return [$this->addPullRepo($this->repos, $dir), $pusher, $dir];
    }

    /** A clone added, its first pull time seeded, and pulled $minutes later. Returns [id, pusher]. */
    private function pulledOnce(int $minutes): array
    {
        [$id, $pusher] = $this->addClone();
        $this->pullSweep();
        $this->pullAfter($minutes);
        $this->assertNotNull($this->pullColumns($id)['pull_started_at'], 'premise: pulled once');
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing left queued');

        return [$id, $pusher];
    }

    private function startedAt(string $id): Carbon
    {
        return Carbon::parse((string) $this->pullColumns($id)['pull_started_at'], 'UTC');
    }

    private function nextAt(string $id): string
    {
        return Carbon::parse((string) $this->pullColumns($id)['pull_next_at'], 'UTC')->toDateTimeString();
    }
}
