<?php

namespace Tests\Feature\Scan\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The real scan path, driven the way the production does it: an add through
 * the HTTP kernel (which queues the check) and `queue:work --once` (drive
 * the job, not the handler). The row helpers assert they found a row unless
 * the caller passes `allowEmpty: true`.
 */
trait ScanChecks
{
    /** The project id the last add() / addAndCheck() created. */
    protected string $lastProjectId;

    /**
     * POST /projects (201) without running the queued check. Returns the
     * project id.
     */
    protected function add(string $path, ?User $user = null): string
    {
        $user ??= $this->makeUser();
        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $path]);
        $response->assertStatus(201, $response->getContent());

        $this->lastProjectId = (string) $response->json('id');

        return $this->lastProjectId;
    }

    /** POST /projects (201) and run the queued check. Returns the project id. */
    protected function addAndCheck(string $path, ?User $user = null): string
    {
        $this->add($path, $user);
        $this->workQueueOnce();

        return $this->lastProjectId;
    }

    /** The project record for $projectId (a raw row; fails when absent). */
    protected function projectRow(string $projectId, bool $allowEmpty = false): ?array
    {
        $row = DB::table('project_portfolio_projects')->where('id', $projectId)->first();
        if ($row === null && !$allowEmpty) {
            $this->fail("no project record for {$projectId}");
        }

        return $row === null ? null : (array) $row;
    }

    /** This node's location row for $projectId (a raw row; fails when absent). */
    protected function locationRow(string $projectId, string $nodeId = self::NODE_A, bool $allowEmpty = false): ?array
    {
        $row = DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->first();
        if ($row === null && !$allowEmpty) {
            $this->fail("no location row for {$projectId} on {$nodeId}");
        }

        return $row === null ? null : (array) $row;
    }

    /** The queued check completed: this node's location row was checked. */
    protected function assertCheckCompleted(): void
    {
        $row = $this->locationRow($this->lastProjectId);
        $this->assertNotNull($row['last_checked_at'], 'the queued check must complete (last_checked_at is set)');
    }

    /**
     * GET the project resource for the last added project (the derived
     * fields — activity_state, at_risk — live there, not in the row).
     */
    protected function show(): array
    {
        $userId = DB::table('project_portfolio_projects')->where('id', $this->lastProjectId)->value('user_id');
        $user = \ClarionApp\Backend\Models\User::find($userId);
        $this->assertNotNull($user, 'the owning user exists');

        $response = $this->actingAs($user)->get($this->api('/projects/'.$this->lastProjectId));
        $response->assertStatus(200);

        return $response->json();
    }

    /**
     * The R9 check-error sentences, fixed and asserted verbatim (they must
     * match `Scan\CheckErrors` when it lands).
     */
    public static function checkSentences(): array
    {
        return [
            'git_missing'        => 'The git program is not available on this node.',
            'git_timeout'        => 'A git command on this project took too long and was stopped.',
            'git_failed'         => 'Git could not read this repository.',
            'git_unsafe_config'  => 'This repository\'s git configuration is not safe to use.',
            'git_outside_allowed' => 'This repository\'s data lies outside the allowed locations.',
            'git_unsafe_command' => 'This git command is not allowed.',
        ];
    }

    /** Assert the location row holds $code and its fixed sentence (and no facts). */
    protected function assertCheckError(string $code, ?string $projectId = null): void
    {
        $row = $this->locationRow($projectId ?? $this->lastProjectId);
        $sentences = self::checkSentences();

        $this->assertSame($code, $row['error_code'], "the check records {$code}");
        $this->assertSame($sentences[$code], $row['error_message'], 'the error message is the fixed sentence');
        $this->assertNotNull($row['last_checked_at'], 'a failed check still sets last_checked_at');
    }
}
