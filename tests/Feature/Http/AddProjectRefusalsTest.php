<?php

namespace Tests\Feature\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\AddRefusals;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-A1: each add refusal (the eight reasons) produced by a real path, in API
 * order; containment before existence (S1); the body is the fixed sentence
 * (≤ 255, no path, user id or node id) and a refusal creates nothing.
 */
class AddProjectRefusalsTest extends TestCase
{
    use AddRefusals;

    private ProjectFixtures $fixtures;

    /** An allowed root and a directory outside it. */
    private string $code;
    private string $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new ProjectFixtures();
        $this->code = $this->fixtures->plainDir('code');
        $this->other = $this->fixtures->plainDir('other');
        $this->allowRoots($this->code);
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    // ---- invalid ---------------------------------------------------------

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
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $response = $this->actingAs($user)->post($this->api('/projects'), $body);

        $this->assertRefusal($response, 'invalid');
        $this->assertNothingCreated($bridge);
    }

    /**
     * A submitted path ≤ 4,096 bytes inside the roots whose resolved real path
     * exceeds 4,096 bytes is refused `invalid` (U4). The real directory is built
     * as deep as the filesystem allows; when the platform cannot resolve a path
     * over 4,096 bytes (PATH_MAX) the case is skipped with a stated reason.
     */
    #[Test]
    public function a_resolved_path_over_4096_bytes_is_invalid(): void
    {
        $deep = $this->buildDeepDirectory();

        if ($deep === null) {
            $this->markTestSkipped(
                'the platform caps resolvable paths at 4,096 bytes (PATH_MAX), so a real path over 4,096 bytes cannot be built'
            );
        }

        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $link = $this->fixtures->symlink($this->code, 'deep', $deep);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $link]);

        $this->assertRefusal($response, 'invalid', $link, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_candidate_over_4096_bytes_through_a_link_and_a_missing_tail_is_invalid(): void
    {
        // FR-004 / U4 without a path the platform cannot build: a link inside
        // the roots to a ~3,000-byte real directory (also inside), followed
        // by ~2,000 bytes of components that do not exist. The submitted
        // path is short; the candidate real location is over 4,096 bytes.
        $real = $this->code;
        for ($i = 0; $i < 15; $i++) {
            $real .= '/'.str_repeat(chr(ord('a') + $i), 200);
        }
        $this->assertTrue(mkdir($real, 0700, true), 'the 3,000-byte directory is built');
        $link = $this->fixtures->symlink($this->code, 'long', $real);
        $path = $link.str_repeat('/'.str_repeat('z', 200), 10);
        $this->assertLessThan(4096, strlen($path), 'the submitted path itself is within the limit');

        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $path]);

        $this->assertRefusal($response, 'invalid', $path, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    // ---- node_not_configured ---------------------------------------------

    #[Test]
    public function a_node_without_an_id_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $this->asNode('');

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);

        $this->assertRefusal($response, 'node_not_configured', $this->code, $user->id, '');
        $this->assertNothingCreated($bridge);
    }

    // ---- no_allowed_locations --------------------------------------------

    #[Test]
    public function a_node_with_no_allowed_locations_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $this->allowRoots(); // clear

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);

        $this->assertRefusal($response, 'no_allowed_locations', $this->code, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    // ---- outside_allowed -------------------------------------------------

    #[Test]
    public function a_directory_outside_the_roots_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->other]);

        $this->assertRefusal($response, 'outside_allowed', $this->other, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_link_out_of_the_roots_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $link = $this->fixtures->symlink($this->code, 'out', $this->other);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $link]);

        $this->assertRefusal($response, 'outside_allowed', $link, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_sibling_sharing_a_prefix_is_outside(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $sibling = $this->fixtures->plainDir('code-old'); // shares the "code" prefix, is not inside it

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $sibling]);

        $this->assertRefusal($response, 'outside_allowed', $sibling, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    // ---- not_found -------------------------------------------------------

    #[Test]
    public function a_nonexistent_path_inside_the_roots_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code.'/does-not-exist']);

        $this->assertRefusal($response, 'not_found', $this->code.'/does-not-exist', $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_dangling_link_inside_the_roots_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $link = $this->fixtures->symlink($this->code, 'dangling', $this->code.'/gone');

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $link]);

        $this->assertRefusal($response, 'not_found', $link, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    // ---- not_directory ---------------------------------------------------

    #[Test]
    public function a_file_is_refused(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $file = $this->code.'/a-file.txt';
        file_put_contents($file, 'x');

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $file]);

        $this->assertRefusal($response, 'not_directory', $file, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    // ---- unreadable ------------------------------------------------------

    #[Test]
    public function an_unreadable_directory_is_refused(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: mode 000 does not block reads, so the refusal cannot be produced');
        }

        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $locked = $this->code.'/locked';
        mkdir($locked, 0700, true);
        $this->fixtures->chmod000($locked);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $locked]);

        $this->assertRefusal($response, 'unreadable', $locked, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    // ---- already_added ---------------------------------------------------

    #[Test]
    public function an_already_added_directory_is_refused(): void
    {
        $user = $this->makeUser();
        $this->seedAdded($this->code, $user->id);
        $bridge = $this->enableRecordingBridge(); // fresh spy, after the seed

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);

        $this->assertRefusal($response, 'already_added', $this->code, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge, 1, 1, 0);
    }

    // ---- containment before existence (S1) --------------------------------

    #[Test]
    public function a_nonexistent_path_outside_the_roots_is_outside_allowed(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $path = $this->other.'/does-not-exist';

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $path]);

        $this->assertRefusal($response, 'outside_allowed', $path, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_file_outside_the_roots_is_outside_allowed(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $file = $this->other.'/a-file.txt';
        file_put_contents($file, 'x');

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $file]);

        $this->assertRefusal($response, 'outside_allowed', $file, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_dangling_link_outside_the_roots_is_outside_allowed(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $link = $this->fixtures->symlink($this->other, 'dangling', $this->other.'/gone');

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $link]);

        $this->assertRefusal($response, 'outside_allowed', $link, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function an_unreadable_directory_outside_the_roots_is_outside_allowed(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: mode 000 does not block reads, so the refusal cannot be produced');
        }

        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $locked = $this->other.'/locked';
        mkdir($locked, 0700, true);
        $this->fixtures->chmod000($locked);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $locked]);

        $this->assertRefusal($response, 'outside_allowed', $locked, $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    #[Test]
    public function a_nonexistent_path_under_a_nontraversable_directory_outside_the_roots_is_outside_allowed(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: a mode-000 ancestor is still traversable, so the candidate cannot be pinned outside the roots');
        }

        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $locked = $this->other.'/locked';
        mkdir($locked, 0700, true);
        $this->fixtures->chmod000($locked);

        // The nearest traversable ancestor is $this->other (outside the roots);
        // the candidate stays outside, so the answer is outside_allowed, not not_found.
        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $locked.'/deeper']);

        $this->assertRefusal($response, 'outside_allowed', $locked.'/deeper', $user->id, self::NODE_A);
        $this->assertNothingCreated($bridge);
    }

    /**
     * Build a directory whose realpath is as long as the platform allows.
     * Returns the realpath when it exceeds 4,096 bytes, otherwise null.
     */
    private function buildDeepDirectory(): ?string
    {
        $base = $this->fixtures->root().'/deep';
        $dir = $base;
        mkdir($dir, 0700, true);

        // Grow the path one 100-byte segment at a time until it can grow no more.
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
