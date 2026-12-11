<?php

namespace Tests\Unit\Pull;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Pull\PullState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PullState::of(project, heldRow, now)`: the resource's `pull` object
 * derived from the record, the location row held on this node (null when
 * it is not held here) and the configuration, written nowhere. The state
 * follows the documented precedence; each result code maps to its group;
 * `backing_off`, `can_pull_now`, `state_message`, `result.needs_setup` and
 * `next_attempt_at` follow the rules below. The expected values are
 * written out here, never read from the code under test.
 */
class PullStateTest extends TestCase
{
    private const KEYS = [
        'node_enabled', 'enabled', 'interval_minutes', 'state', 'state_message', 'result',
        'commits', 'ahead', 'behind', 'fetched_at', 'next_attempt_at', 'backing_off', 'can_pull_now',
    ];

    /** The state sentences. */
    private const STATE_SENTENCES = [
        'off_node' => 'Pulling is turned off on this node. It can be turned on under Pulling on the Portfolio settings screen.',
        'off'      => 'Pulling is switched off for this project on this node.',
        'paused'   => 'Not pulled while the project is paused.',
        'missing'  => 'Not pulled while the directory is missing.',
        'queued'   => 'A pull is waiting to start.',
        'pulling'  => 'Pulling now.',
        'never'    => 'Not pulled yet. The first pull is due within the pull interval.',
    ];

    /** The states in which Pull now is not offered. */
    private const NO_PULL_NOW = ['off_node', 'paused', 'missing', 'off', 'pulling', 'queued'];

    /** code => [group, setup], for every result code. */
    private const CODES = [
        'pulled'                => ['pulled', false],
        'up_to_date'            => ['up_to_date', false],
        'ahead'                 => ['ahead', false],
        'diverged'              => ['diverged', false],
        'uncommitted_in_way'    => ['refused', false],
        'local_file_in_way'     => ['refused', false],
        'filtered_files'        => ['refused', false],
        'no_upstream'           => ['refused', false],
        'no_remote'             => ['refused', false],
        'detached'              => ['refused', false],
        'unborn'                => ['refused', false],
        'operation_in_progress' => ['refused', false],
        'upstream_gone'         => ['refused', false],
        'shallow'               => ['refused', false],
        'outside_allowed'       => ['refused', false],
        'git_outside_allowed'   => ['refused', false],
        'relocated'             => ['refused', false],
        'directory_missing'     => ['refused', false],
        'unreadable'            => ['refused', true],
        'not_writable'          => ['refused', true],
        'other_owner'           => ['refused', true],
        'unsupported_remote'    => ['refused', true],
        'unsafe_config'         => ['refused', true],
        'git_missing'           => ['refused', true],
        'credentials_missing'   => ['failed', true],
        'credentials_refused'   => ['failed', true],
        'ssh_key_refused'       => ['failed', true],
        'unknown_host_key'      => ['failed', true],
        'unreachable'           => ['failed', false],
        'remote_timeout'        => ['failed', false],
        'remote_not_found'      => ['failed', false],
        'fetch_failed'          => ['failed', false],
        'update_failed'         => ['failed', false],
        'pull_failed'           => ['failed', false],
        'busy'                  => ['stopped', false],
        'changed_meanwhile'     => ['stopped', false],
        'stopped'               => ['stopped', false],
        'interrupted'           => ['interrupted', false],
    ];

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-12-09 12:00:00', 'UTC');
        config(['project-portfolio.pull_enabled' => true, 'project-portfolio.pull_interval_minutes' => 60]);
    }

    #[Test]
    public function there_is_no_pull_object_unless_the_project_is_held_here_and_a_git_repository(): void
    {
        $this->assertNull(PullState::of($this->project(), null, $this->now), 'not held here');
        $this->assertNull(PullState::of($this->project(['kind' => 'plain']), $this->row(), $this->now), 'a plain directory');
        $this->assertNull(PullState::of($this->project(['kind' => 'plain']), null, $this->now));

        $pull = PullState::of($this->project(), $this->row(), $this->now);
        $this->assertIsArray($pull, 'held here and git');
        $this->assertSame(self::KEYS, array_keys($pull), 'exactly the pull object\'s keys, in order');
    }

    #[Test]
    public function the_state_follows_the_precedence(): void
    {
        // Every condition at once; each is then taken away in turn.
        config(['project-portfolio.pull_enabled' => false]);
        $project = $this->project(['paused' => true, 'missing' => true]);
        $row = $this->row([
            'pull_enabled'        => false,
            'pull_interrupted_at' => $this->now->copy()->subMinutes(30),
            'pull_attempt_id'     => '33333333-3333-4333-8333-333333333333',
            'pull_started_at'     => $this->now->copy()->subSeconds(10),
            'pull_until'          => $this->now->copy()->addSeconds(110),
            'pull_phase'          => 'checking',
            'pull_queued_token'   => '44444444-4444-4444-8444-444444444444',
            'pull_queued_at'      => $this->now->copy()->subMinute(),
        ] + $this->recorded('diverged', 'Diverged from its upstream: behind 2, ahead 1. It needs you: Clarion only fast-forwards.'));

        $this->assertState('off_node', $project, $row);
        config(['project-portfolio.pull_enabled' => true]);
        $this->assertState('paused', $project, $row);
        $project->paused = false;
        $this->assertState('missing', $project, $row);
        $project->missing = false;
        $this->assertState('off', $project, $row);
        $row->pull_enabled = true;
        $this->assertState('interrupted', $project, $row);
        $row->pull_interrupted_at = null;
        $this->assertState('pulling', $project, $row);
        $row->pull_until = $this->now->copy()->subSecond();
        $this->assertState('queued', $project, $row, 'a lapsed lease is not pulling');
        $row->pull_queued_token = null;
        $this->assertState('diverged', $project, $row);
        $row->pull_result = null;
        $row->pull_message = null;
        $row->pull_result_at = null;
        $this->assertState('never', $project, $row);
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function codes(): array
    {
        $cases = [];
        foreach (self::CODES as $code => [$group, $setup]) {
            $cases[$code] = [$code, $group, $setup];
        }

        return $cases;
    }

    #[DataProvider('codes')]
    #[Test]
    public function each_result_code_shows_its_group_its_message_and_whether_it_needs_setup(string $code, string $group, bool $setup): void
    {
        $message = 'The stored sentence of '.$code.'.';
        $row = $this->row($this->recorded($code, $message));

        $pull = PullState::of($this->project(), $row, $this->now);

        $this->assertSame($group, $pull['state']);
        $this->assertSame($message, $pull['state_message'], 'the result\'s message');
        $this->assertSame([
            'code'        => $code,
            'message'     => $message,
            'at'          => $this->now->copy()->subMinutes(5)->toIso8601String(),
            'needs_setup' => $setup,
        ], $pull['result']);
        $this->assertTrue($pull['can_pull_now'], 'Pull now is offered after any result');
    }

    #[Test]
    public function the_seven_states_say_their_own_sentence_and_offer_pull_now_only_when_they_may(): void
    {
        $cases = [
            'off_node' => [fn () => config(['project-portfolio.pull_enabled' => false]), [], []],
            'paused'   => [null, ['paused' => true], []],
            'missing'  => [null, ['missing' => true], []],
            'off'      => [null, [], ['pull_enabled' => false]],
            'pulling'  => [null, [], ['pull_attempt_id' => '33333333-3333-4333-8333-333333333333', 'pull_started_at' => $this->now, 'pull_until' => $this->now->copy()->addMinutes(2), 'pull_phase' => 'checking']],
            'queued'   => [null, [], ['pull_queued_token' => '44444444-4444-4444-8444-444444444444', 'pull_queued_at' => $this->now]],
            'never'    => [null, [], []],
        ];

        foreach ($cases as $state => [$before, $projectValues, $rowValues]) {
            config(['project-portfolio.pull_enabled' => true]);
            if ($before !== null) {
                $before();
            }
            $pull = PullState::of($this->project($projectValues), $this->row($rowValues), $this->now);

            $this->assertSame($state, $pull['state']);
            $this->assertSame(self::STATE_SENTENCES[$state], $pull['state_message'], "the {$state} sentence");
            $this->assertSame(! in_array($state, self::NO_PULL_NOW, true), $pull['can_pull_now'], "Pull now for {$state}");
            $this->assertSame($state !== 'off_node', $pull['node_enabled']);
            $this->assertSame($state !== 'off', $pull['enabled']);
        }

        // Interrupted: the stored sentence, and Pull now is offered.
        $pull = PullState::of($this->project(), $this->row(['pull_interrupted_at' => $this->now->copy()->subHour()] + $this->recorded('interrupted', 'The interrupted sentence.')), $this->now);
        $this->assertSame('interrupted', $pull['state']);
        $this->assertSame('The interrupted sentence.', $pull['state_message']);
        $this->assertTrue($pull['can_pull_now']);
    }

    #[Test]
    public function backing_off_needs_a_failure_and_a_wait_still_to_come(): void
    {
        $next = $this->now->copy()->addMinutes(90);
        $failing = $this->row(['pull_failures' => 2, 'pull_next_at' => $next] + $this->recorded('unreachable', 'Not pulled: the remote could not be reached.'));
        $pull = PullState::of($this->project(), $failing, $this->now);
        $this->assertTrue($pull['backing_off']);
        $this->assertSame($next->toIso8601String(), $pull['next_attempt_at'], 'the next attempt while backing off');
        $this->assertSame('failed', $pull['state']);
        $this->assertTrue($pull['can_pull_now'], 'Pull now ignores the back-off');

        $over = $this->row(['pull_failures' => 2, 'pull_next_at' => $this->now->copy()->subMinute()] + $this->recorded('unreachable', 'x'));
        $this->assertFalse(PullState::of($this->project(), $over, $this->now)['backing_off'], 'the wait is over');

        $due = $this->row(['pull_failures' => 2, 'pull_next_at' => $this->now->copy()] + $this->recorded('unreachable', 'x'));
        $this->assertFalse(PullState::of($this->project(), $due, $this->now)['backing_off'], 'due now is not a wait to come');

        // Started 5 minutes ago with the 60-minute interval: due in 55.
        $scheduled = $this->now->copy()->addMinutes(55);
        $noFailure = $this->row(['pull_failures' => 0, 'pull_next_at' => $scheduled] + $this->recorded('pulled', 'x'));
        $this->assertFalse(PullState::of($this->project(), $noFailure, $this->now)['backing_off'], 'a scheduled time after a success is not a back-off');
        $this->assertSame($scheduled->toIso8601String(), PullState::of($this->project(), $noFailure, $this->now)['next_attempt_at'], 'not backing off: the row\'s due time');
    }

    #[Test]
    public function the_figures_come_from_the_row_and_the_interval_from_the_configuration(): void
    {
        config(['project-portfolio.pull_interval_minutes' => 30]);
        $fetched = $this->now->copy()->subMinutes(5);
        $row = $this->row(['pull_commits' => 2, 'pull_ahead' => 0, 'pull_behind' => 0, 'pull_fetched_at' => $fetched] + $this->recorded('pulled', 'Pulled 2 commit(s) from its upstream.'));

        $pull = PullState::of($this->project(), $row, $this->now);

        $this->assertSame(60, $pull['interval_minutes'], 'an interval below 60 is shown as 60');
        $this->assertSame(2, $pull['commits']);
        $this->assertSame(0, $pull['ahead']);
        $this->assertSame(0, $pull['behind']);
        $this->assertSame($fetched->toIso8601String(), $pull['fetched_at']);
        $this->assertFalse($pull['backing_off']);
    }

    // ------------------------------------------------------------------

    private function assertState(string $state, Project $project, ProjectLocation $row, string $message = ''): void
    {
        $pull = PullState::of($project, $row, $this->now);
        $this->assertIsArray($pull);
        $this->assertSame($state, $pull['state'], $message !== '' ? $message : "precedence: {$state}");
    }

    /** A live git project held on node A (not saved). */
    private function project(array $values = []): Project
    {
        $project = new Project();
        $project->forceFill($values + [
            'id'             => '55555555-5555-4555-8555-555555555555',
            'user_id'        => '66666666-6666-4666-8666-666666666666',
            'node_id'        => self::NODE_A,
            'holder_epoch'   => 1,
            'name'           => 'repo',
            'directory_name' => 'repo',
            'kind'           => 'git',
            'paused'         => false,
            'missing'        => false,
            'first_seen_at'  => $this->now->copy()->subDay(),
        ]);

        return $project;
    }

    /** Node A's location row of that project with every pull column at its migration default, then $values (not saved). */
    private function row(array $values = []): ProjectLocation
    {
        $row = new ProjectLocation();
        $row->forceFill($values + [
            'node_id'       => self::NODE_A,
            'project_id'    => '55555555-5555-4555-8555-555555555555',
            'holder_epoch'  => 1,
            'path'          => '/srv/code/repo',
            'path_hash'     => hash('sha256', '/srv/code/repo'),
            'next_check_at' => $this->now->copy()->addMinutes(10),
            'pull_enabled'  => true,
            'pull_failures' => 0,
        ]);

        return $row;
    }

    /** @return array<string, mixed> a result recorded 5 minutes ago */
    private function recorded(string $code, string $message): array
    {
        return [
            'pull_result'     => $code,
            'pull_message'    => $message,
            'pull_result_at'  => $this->now->copy()->subMinutes(5),
            'pull_started_at' => $this->now->copy()->subMinutes(5),
            'pull_next_at'    => $this->now->copy()->addMinutes(55),
        ];
    }
}
