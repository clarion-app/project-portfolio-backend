<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\ActionRefusals;
use Tests\Feature\Http\Concerns\AddRefusals;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Q-V2 (US8): a refused move. Every add refusal, by the same real paths as the
 * add (T028), in add order; `409 already_held_here` on the holding node for
 * the same real path and for another spelling of it (a different path is a
 * repoint, T090); `404` for another user's, a trashed or an unknown project.
 * A refused move changes nothing: the record, every location row and the
 * published items are unchanged, and the sentence is ≤ 255 bytes with no path.
 */
class MoveRefusalsTest extends TestCase
{
    use ScanChecks;
    use AddRefusals;

    private ProjectFixtures $fixtures;

    /** The project being moved (held by node A) and its owner. */
    private string $projectId;
    private \ClarionApp\Backend\Models\User $owner;

    /** An allowed root, a directory outside it, and the moved project's directory. */
    private string $code;
    private string $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new ProjectFixtures();
        $this->code = $this->fixtures->plainDir('code');
        $this->other = $this->fixtures->plainDir('other');
        $this->allowRoots($this->code);

        $this->owner = $this->makeUser();
        $this->asNode(self::NODE_A);
        $this->projectId = $this->add($this->code, $this->owner);
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    /** POST /projects/{id}/move as $user on the current node. */
    private function move(string $path, ?\ClarionApp\Backend\Models\User $user = null): TestResponse
    {
        $user ??= $this->owner;

        return $this->actingAs($user)->post($this->api('/projects/'.$this->projectId.'/move'), ['path' => $path]);
    }

    /** The record and every location row, as a comparable snapshot. */
    private function snapshot(): array
    {
        return [
            'record'    => (array) DB::table('project_portfolio_projects')->first(),
            'locations' => DB::table('project_portfolio_locations')->orderBy('node_id')->orderBy('project_id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    /** Assert a refused move changed nothing: the record, the location rows and the published items. */
    private function assertUnchanged(array $before, RecordingMultiChain $bridge, int $publishedBefore): void
    {
        $this->assertSame($before['record'], (array) DB::table('project_portfolio_projects')->first(), 'a refused move leaves the record unchanged');
        $this->assertSame($before['locations'], DB::table('project_portfolio_locations')->orderBy('node_id')->orderBy('project_id')->get()->map(fn ($row) => (array) $row)->all(), 'a refused move leaves every location row unchanged');
        $this->assertSame($publishedBefore, count($bridge->published), 'a refused move publishes nothing');
    }

    /**
     * Assert a 409 refusal body (the action's fixed sentence, ≤ 255 bytes,
     * no path/user/node id). A local copy of ActionRefusals::assertConflict;
     * the action's sentences are read through an anonymous class (a direct
     * static call on the trait cannot resolve its self:: constants).
     */
    protected function assertConflict(
        TestResponse $response,
        string $reason,
        ?string $path = null,
        ?string $userId = null,
        ?string $nodeId = null,
    ): void {
        $sentence = (new class { use ActionRefusals; })->sentences()[$reason];

        $response->assertStatus(409);
        $response->assertJson(['reason' => $reason, 'message' => $sentence]);

        $message = (string) $response->json('message');
        $this->assertLessThanOrEqual(255, strlen($message), "the {$reason} sentence is ≤ 255 bytes");
        if ($path !== null) {
            $this->assertFalse(str_contains($message, $path), "the {$reason} sentence must not contain the path");
        }
        if ($userId !== null) {
            $this->assertFalse(str_contains($message, $userId), "the {$reason} sentence must not contain the user id");
        }
        if ($nodeId !== null && $nodeId !== '') {
            $this->assertFalse(str_contains($message, $nodeId), "the {$reason} sentence must not contain the node id");
        }
    }

    // ---- invalid (request level) -----------------------------------------

    /** @return array<string, array{0: array}> */
    public static function invalidPaths(): array
    {
        return [
            'missing'  => [[]],
            'relative' => [['path' => 'some/relative/path']],
            'nul'      => [['path' => "/some\0path"]],
            'too long' => [['path' => '/'.str_repeat('a', 4096)]], // 4,097 bytes
        ];
    }

    #[DataProvider('invalidPaths')]
    #[Test]
    public function an_invalid_path_is_refused(array $body): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->actingAs($this->owner)->post($this->api('/projects/'.$this->projectId.'/move'), $body);

        $this->assertRefusal($response, 'invalid');
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    /**
     * A submitted path ≤ 4,096 bytes inside the roots whose resolved real path
     * exceeds 4,096 bytes is refused `invalid` (U4). Skipped with a stated
     * reason on a platform that caps resolvable paths at 4,096 bytes (PATH_MAX).
     */
    #[Test]
    public function a_resolved_path_over_4096_bytes_is_invalid(): void
    {
        $deep = $this->buildDeepDirectory();
        if ($deep === null) {
            $this->markTestSkipped('the platform caps resolvable paths at 4,096 bytes (PATH_MAX), so a real path over 4,096 bytes cannot be built');
        }

        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $link = $this->fixtures->symlink($this->code, 'deep', $deep);

        $response = $this->move($link);

        $this->assertRefusal($response, 'invalid', $link, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    #[Test]
    public function a_candidate_over_4096_bytes_through_a_link_and_a_missing_tail_is_invalid(): void
    {
        // As for adding: a link to a ~3,000-byte real directory plus ~2,000
        // bytes that do not exist; the candidate is over 4,096 bytes.
        $real = $this->code;
        for ($i = 0; $i < 15; $i++) {
            $real .= '/'.str_repeat(chr(ord('a') + $i), 200);
        }
        $this->assertTrue(mkdir($real, 0700, true), 'the 3,000-byte directory is built');
        $link = $this->fixtures->symlink($this->code, 'long', $real);
        $path = $link.str_repeat('/'.str_repeat('z', 200), 10);
        $this->assertLessThan(4096, strlen($path), 'the submitted path itself is within the limit');

        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->move($path);

        $this->assertRefusal($response, 'invalid', $path, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- node_not_configured ---------------------------------------------

    #[Test]
    public function a_node_without_an_id_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $this->asNode('');

        $response = $this->move($this->code);

        $this->assertRefusal($response, 'node_not_configured', $this->code, $this->owner->id, '');
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- no_allowed_locations --------------------------------------------

    #[Test]
    public function a_node_with_no_allowed_locations_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $this->allowRoots(); // clear

        $response = $this->move($this->code);

        $this->assertRefusal($response, 'no_allowed_locations', $this->code, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- outside_allowed -------------------------------------------------

    #[Test]
    public function a_directory_outside_the_roots_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->move($this->other);

        $this->assertRefusal($response, 'outside_allowed', $this->other, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    #[Test]
    public function a_link_out_of_the_roots_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $link = $this->fixtures->symlink($this->code, 'out', $this->other);

        $response = $this->move($link);

        $this->assertRefusal($response, 'outside_allowed', $link, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    #[Test]
    public function a_sibling_sharing_a_prefix_is_outside(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $sibling = $this->fixtures->plainDir('code-old'); // shares the "code" prefix, is not inside it

        $response = $this->move($sibling);

        $this->assertRefusal($response, 'outside_allowed', $sibling, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    #[Test]
    public function a_nonexistent_path_outside_the_roots_is_outside_allowed(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $path = $this->other.'/does-not-exist';

        $response = $this->move($path);

        $this->assertRefusal($response, 'outside_allowed', $path, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- not_found -------------------------------------------------------

    #[Test]
    public function a_nonexistent_path_inside_the_roots_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->move($this->code.'/does-not-exist');

        $this->assertRefusal($response, 'not_found', $this->code.'/does-not-exist', $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- not_directory ---------------------------------------------------

    #[Test]
    public function a_file_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $file = $this->code.'/a-file.txt';
        file_put_contents($file, 'x');

        $response = $this->move($file);

        $this->assertRefusal($response, 'not_directory', $file, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- unreadable ------------------------------------------------------

    #[Test]
    public function an_unreadable_directory_is_refused(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: mode 000 does not block reads, so the refusal cannot be produced');
        }

        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        $locked = $this->code.'/locked';
        mkdir($locked, 0700, true);
        $this->fixtures->chmod000($locked);

        $response = $this->move($locked);

        $this->assertRefusal($response, 'unreadable', $locked, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- already_added ---------------------------------------------------

    #[Test]
    public function a_move_to_a_path_already_added_by_another_user_is_refused(): void
    {
        $other = $this->makeUser();
        $this->seedAdded($this->other, $other->id); // another user's project at $this->other
        $this->allowRoots($this->code, $this->other);
        $bridge = $this->enableRecordingBridge(); // fresh spy, after the seed
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->move($this->other);

        $this->assertRefusal($response, 'already_added', $this->other, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    #[Test]
    public function a_move_to_a_path_already_added_by_this_users_other_project_is_refused(): void
    {
        $this->seedAdded($this->other, $this->owner->id); // this user's other project at $this->other
        $this->allowRoots($this->code, $this->other);
        $bridge = $this->enableRecordingBridge(); // fresh spy, after the seed
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->move($this->other);

        $this->assertRefusal($response, 'already_added', $this->other, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- already_held_here -----------------------------------------------

    #[Test]
    public function a_move_here_to_the_same_real_path_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);

        $response = $this->move($this->code); // the project's own path (held by A)

        $this->assertConflict($response, 'already_held_here', $this->code, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    #[Test]
    public function a_move_here_to_another_spelling_of_the_same_path_is_refused(): void
    {
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $publishedBefore = count($bridge->published);
        // Another spelling of the same real path: a link that resolves to it.
        $link = $this->fixtures->symlink($this->fixtures->root(), 'code-link', $this->code);

        $response = $this->move($link);

        $this->assertConflict($response, 'already_held_here', $link, $this->owner->id, self::NODE_A);
        $this->assertUnchanged($before, $bridge, $publishedBefore);
    }

    // ---- 404 -------------------------------------------------------------

    #[Test]
    public function another_users_project_is_404_identical_to_an_unknown_id(): void
    {
        $other = $this->makeUser();
        $theirs = $this->seedAdded($this->fixtures->plainDir('theirs'), $other->id);

        $theirsResponse = $this->actingAs($this->owner)->post($this->api('/projects/'.$theirs.'/move'), ['path' => $this->code]);
        $unknown = $this->actingAs($this->owner)->post($this->api('/projects/'.\Illuminate\Support\Str::uuid().'/move'), ['path' => $this->code]);

        $theirsResponse->assertStatus(404);
        $unknown->assertStatus(404);
        $this->assertSame($theirsResponse->status(), $unknown->status(), 'another user\'s project is 404, identical to an unknown id');
    }

    #[Test]
    public function a_trashed_project_is_404(): void
    {
        // Trash the moved project (a removal on A).
        $this->actingAs($this->owner)->delete($this->api('/projects/'.$this->projectId))->assertStatus(204);

        $response = $this->move($this->code);

        $response->assertStatus(404);
    }

    // ------------------------------------------------------------------

    /**
     * Build a directory whose realpath is as long as the platform allows.
     * Returns the realpath when it exceeds 4,096 bytes, otherwise null.
     */
    private function buildDeepDirectory(): ?string
    {
        $base = $this->fixtures->root().'/deep';
        $dir = $base;
        mkdir($dir, 0700, true);

        for ($i = 0; $i < 64; $i++) {
            $next = $dir.'/'.str_repeat('a', 100);
            if (!@mkdir($next, 0700, true)) {
                break;
            }
            $dir = $next;
        }

        $real = realpath($dir);

        return ($real !== false && strlen($real) > 4096) ? $real : null;
    }
}
