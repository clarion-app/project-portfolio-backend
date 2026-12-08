<?php

namespace Tests\Unit\Models;

use Carbon\Carbon;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

/**
 * DM: Project is bridged (UUID key, timestamps, soft deletes), names its
 * own stream, and casts booleans, datetimes and languages as JSON.
 * ProjectLocation is not bridged; its composite key (node_id, project_id)
 * scopes every save and delete to one node, so one node's row never
 * touches another node's row for the same project. Every string column
 * written from disk or from a user is cut in the model (TextCut,
 * multibyte-safe, control characters removed) before saving, in the mode
 * the design names for that column.
 */
class ModelBoundaryTest extends TestCase
{
    // --- Project: bridge, stream, UUID key, soft deletes, casts ---

    #[Test]
    public function the_project_model_is_bridged_and_names_the_package_stream(): void
    {
        $this->assertTrue(
            in_array(EloquentMultiChainBridge::class, class_uses_recursive(Project::class)),
            'Project uses EloquentMultiChainBridge'
        );
        $this->assertSame(
            'project_portfolio_projects',
            (new ReflectionProperty(Project::class, 'stream'))->getValue(new Project()),
            "Project's stream is project_portfolio_projects"
        );
    }

    #[Test]
    public function the_project_model_soft_deletes(): void
    {
        $this->assertTrue(
            in_array(SoftDeletes::class, class_uses_recursive(Project::class)),
            'Project soft-deletes'
        );
    }

    #[Test]
    public function the_project_model_casts_booleans_datetimes_and_languages_json(): void
    {
        $casts = (new Project())->getCasts();

        foreach (['git_detached', 'git_has_upstream', 'file_count_capped', 'paused', 'missing'] as $column) {
            $this->assertArrayHasKey($column, $casts, "cast for $column");
            $this->assertStringStartsWith('boolean', (string) $casts[$column], "cast for $column");
        }

        foreach (['first_seen_at', 'last_change_at', 'git_uncommitted_since', 'git_last_commit_at', 'plain_newest_mtime'] as $column) {
            $this->assertArrayHasKey($column, $casts, "cast for $column");
            $this->assertStringStartsWith('datetime', (string) $casts[$column], "cast for $column");
        }

        $this->assertArrayHasKey('languages', $casts, 'cast for languages');
        $this->assertContains($casts['languages'], ['array', 'json'], 'languages is a JSON cast');
    }

    #[Test]
    public function a_new_project_gets_a_uuid_key(): void
    {
        $project = new Project([
            'user_id'        => $this->makeUser()->id,
            'node_id'        => self::NODE_A,
            'location_key'   => (string) Str::uuid(),
            'holder_epoch'   => 1,
            'name'           => 'alpha',
            'directory_name' => 'alpha',
            'kind'           => 'git',
            'first_seen_at'  => Carbon::now(),
        ]);
        $project->save();

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            (string) $project->getKey(),
            'the key is a UUID'
        );
    }

    // --- ProjectLocation: no bridge, composite key ---

    #[Test]
    public function the_location_model_is_not_bridged(): void
    {
        $this->assertFalse(
            in_array(EloquentMultiChainBridge::class, class_uses_recursive(ProjectLocation::class)),
            'ProjectLocation must not use the bridge trait'
        );
    }

    #[Test]
    public function saving_and_deleting_one_nodes_row_leaves_the_others_untouched(): void
    {
        $projectId = (string) Str::uuid();

        $nodeA = new ProjectLocation([
            'node_id'       => self::NODE_A,
            'project_id'    => $projectId,
            'holder_epoch'  => 1,
            'path'          => '/a',
            'path_hash'     => str_repeat('a', 64),
            'next_check_at' => Carbon::now(),
        ]);
        $nodeA->save();

        $nodeB = new ProjectLocation([
            'node_id'       => self::NODE_B,
            'project_id'    => $projectId,
            'holder_epoch'  => 2,
            'path'          => '/b',
            'path_hash'     => str_repeat('b', 64),
            'next_check_at' => Carbon::now(),
        ]);
        $nodeB->save();

        // Updating node A's row must not write to node B's row.
        $nodeA->fingerprint = str_repeat('c', 64);
        $nodeA->save();

        $nodeBFromDb = $this->locationRow(self::NODE_B, $projectId);
        $this->assertNotNull($nodeBFromDb, 'node B row still exists after saving node A');
        $this->assertNull($nodeBFromDb->fingerprint, 'saving node A must not write to node B');

        // Deleting node A's row must leave node B's row in place.
        $nodeA->delete();

        $this->assertNull($this->locationRow(self::NODE_A, $projectId), 'node A row is gone after the delete');
        $this->assertNotNull($this->locationRow(self::NODE_B, $projectId), 'node B row survives the delete of node A');
    }

    private function locationRow(string $nodeId, string $projectId): ?object
    {
        return ProjectLocation::where('node_id', $nodeId)->where('project_id', $projectId)->first();
    }

    // --- Cuts applied in the model, before saving ---

    #[Test]
    public function oversized_values_are_cut_to_the_design_limits_in_the_design_mode(): void
    {
        $raw = $this->rawValue(); // 1,000 characters: control characters and whitespace runs

        $project = new Project([
            'user_id'                => $this->makeUser()->id,
            'node_id'                => self::NODE_A,
            'location_key'           => (string) Str::uuid(),
            'holder_epoch'           => 1,
            'name'                   => $raw,
            'directory_name'         => $raw,
            'kind'                   => 'git',
            'first_seen_at'          => Carbon::now(),
            'git_branch'             => $raw,
            'git_last_commit_subject' => $raw,
            'manifest_name'          => $raw,
            'manifest_description'   => $raw,
        ]);
        $project->save();

        $stored = Project::whereKey($project->getKey())->first();
        $this->assertNotNull($stored, 'the project is stored');

        // line() mode: strip control characters, collapse whitespace runs, trim.
        $this->assertSame($this->lineCut($raw, 120), $stored->name, 'name is cut with line() to 120');
        $this->assertSame($this->lineCut($raw, 120), $stored->manifest_name, 'manifest_name is cut with line() to 120');
        $this->assertSame($this->lineCut($raw, 255), $stored->git_last_commit_subject, 'git_last_commit_subject is cut with line() to 255');
        $this->assertSame($this->lineCut($raw, 500), $stored->manifest_description, 'manifest_description is cut with line() to 500');

        // cut() mode: strip control characters only — byte-for-byte what is on disk.
        $this->assertSame($this->plainCut($raw, 255), $stored->directory_name, 'directory_name is cut with cut() to 255');
        $this->assertSame($this->plainCut($raw, 255), $stored->git_branch, 'git_branch is cut with cut() to 255');
    }

    /** 1,000 characters: leading spaces, C0/DEL/C1 control characters, whitespace runs, then a long run. */
    private function rawValue(): string
    {
        return "  \x00hello\x7f  \t world \x85".str_repeat('x ', 490);
    }

    /** Expected cut() result, computed independently: strip C0/DEL/C1, multibyte-safe cut. */
    private function plainCut(string $raw, int $limit): string
    {
        return mb_substr($this->stripControls($raw), 0, $limit, 'UTF-8');
    }

    /** Expected line() result, computed independently: strip, collapse every whitespace run to one space, trim, multibyte-safe cut. */
    private function lineCut(string $raw, int $limit): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $this->stripControls($raw)) ?? '';

        return mb_substr(trim($collapsed), 0, $limit, 'UTF-8');
    }

    /** Strip C0/DEL/C1 control characters, multibyte-safe (independent of the production implementation). */
    private function stripControls(string $value): string
    {
        // C0 (0x00..0x1F) and DEL (0x7F): single bytes, never part of a UTF-8 sequence.
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';

        // C1 codepoints U+0080..U+009F: the two-byte sequences \xC2\x80 .. \xC2\x9F.
        $value = preg_replace('/\xC2[\x80-\x9F]/', '', $value) ?? '';

        // Drop any stray byte 0x80..0x9F (such as \x85) that is not the
        // continuation byte of a valid two-byte sequence (those were removed
        // above, so what remains here is a stray byte).
        $value = preg_replace('/[\x80-\x9F]/', '', $value) ?? '';

        return $value;
    }
}
