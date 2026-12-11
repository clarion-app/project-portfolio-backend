<?php

namespace Tests\Feature\Http\Concerns;

use ClarionApp\ProjectPortfolio\Portfolio\HolderEpoch;
use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\RecordingMultiChain;

/**
 * The eight add-refusal sentences from contracts/api.md, fixed and asserted
 * verbatim. A shared helper proves a 422 body is the exact sentence (≤ 255
 * bytes, no path, user id or node id) and that a refused add created nothing.
 */
trait AddRefusals
{
    public const INVALID = 'Enter the full path of a directory, starting with "/" and no longer than 4,096 bytes.';
    public const NODE_NOT_CONFIGURED = 'This node has no node id yet, so it cannot hold projects. The node owner must finish the node\'s setup.';
    public const NO_ALLOWED_LOCATIONS = 'No allowed location on this node exists yet. Add one under Allowed locations on the Portfolio settings screen before adding projects.';
    public const OUTSIDE_ALLOWED = 'That path lies outside the locations this node allows. They are listed under Allowed locations on the Portfolio settings screen.';
    public const NOT_FOUND = 'That path does not exist on this node.';
    public const NOT_DIRECTORY = 'That path is not a directory.';
    public const UNREADABLE = 'That directory cannot be read. The operating system account that runs Clarion\'s background work needs read access to it.';
    public const ALREADY_ADDED = 'That directory is already added on this node.';

    /** @return array<string, string> reason → sentence, in API order */
    public static function sentences(): array
    {
        return [
            'invalid'              => self::INVALID,
            'node_not_configured' => self::NODE_NOT_CONFIGURED,
            'no_allowed_locations' => self::NO_ALLOWED_LOCATIONS,
            'outside_allowed'      => self::OUTSIDE_ALLOWED,
            'not_found'           => self::NOT_FOUND,
            'not_directory'       => self::NOT_DIRECTORY,
            'unreadable'          => self::UNREADABLE,
            'already_added'       => self::ALREADY_ADDED,
        ];
    }

    /**
     * Assert a 422 refusal body: the exact reason and the fixed sentence,
     * ≤ 255 bytes, containing no path, user id or node id.
     */
    protected function assertRefusal(
        TestResponse $response,
        string $reason,
        ?string $path = null,
        ?string $userId = null,
        ?string $nodeId = null,
    ): void {
        $sentence = self::sentences()[$reason];

        $response->assertStatus(422);
        $response->assertJson(['reason' => $reason, 'message' => $sentence]);

        $message = (string) $response->json('message');
        $this->assertLessThanOrEqual(255, strlen($message), "the {$reason} sentence is ≤ 255 bytes");
        if ($path !== null) {
            $this->assertFalse(str_contains($message, $path), "the {$reason} sentence must not contain the path");
        }
        if ($userId !== null) {
            $this->assertFalse(str_contains($message, $userId), "the {$reason} sentence must not contain the user id");
        }
        // An empty node id is the "unset node" sentinel: there is no id to
        // leak, so the check is vacuous (str_contains(…, '') is always true).
        if ($nodeId !== null && $nodeId !== '') {
            $this->assertFalse(str_contains($message, $nodeId), "the {$reason} sentence must not contain the node id");
        }
    }

    /**
     * Assert a refusal created nothing: the package tables and the queue hold
     * exactly what was there before, and (with a recording bridge) nothing is
     * published.
     */
    protected function assertNothingCreated(
        ?RecordingMultiChain $bridge,
        int $projects = 0,
        int $locations = 0,
        int $jobs = 0,
    ): void {
        $this->assertSame($projects, DB::table('project_portfolio_projects')->count(), 'a refused add creates no project record');
        $this->assertSame($locations, DB::table('project_portfolio_locations')->count(), 'a refused add creates no location row');
        $this->assertSame($jobs, DB::table('jobs')->count(), 'a refused add queues no job');
        if ($bridge !== null) {
            $this->assertSame([], $bridge->published, 'a refused add publishes nothing');
        }
    }

    /**
     * Seed a live project and this node's location row for $path (a prior add),
     * by raw insert so no publish happens. Returns the project id.
     */
    protected function seedAdded(string $path, string $userId, string $nodeId = self::NODE_A): string
    {
        $projectId = (string) Str::uuid();
        $epoch = HolderEpoch::next(null);

        DB::table('project_portfolio_projects')->insert([
            'id'               => $projectId,
            'user_id'          => $userId,
            'node_id'          => $nodeId,
            'location_key'     => LocationKey::for($nodeId, $path),
            'holder_epoch'     => $epoch,
            'name'             => basename($path),
            'directory_name'   => basename($path),
            'kind'             => 'plain',
            'first_seen_at'    => now()->toDateTimeString(),
            'created_at'       => now()->toDateTimeString(),
            'updated_at'       => now()->toDateTimeString(),
        ]);

        DB::table('project_portfolio_locations')->insert([
            'node_id'            => $nodeId,
            'project_id'         => $projectId,
            'holder_epoch'       => $epoch,
            'path'               => $path,
            'path_hash'          => hash('sha256', $path),
            'next_check_at'      => now()->toDateTimeString(),
            'check_requested_at' => now()->toDateTimeString(),
            'created_at'         => now()->toDateTimeString(),
            'updated_at'         => now()->toDateTimeString(),
        ]);

        return $projectId;
    }
}
