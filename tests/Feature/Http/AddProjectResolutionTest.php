<?php

namespace Tests\Feature\Http;

use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-A2: resolution before the checks — a trailing slash, `..` segments and a
 * link into an allowed root are accepted and stored at the real path
 * (path_hash = SHA-256 of it, directory_name = its basename, location_key =
 * LocationKey::for(node, real path)).
 */
class AddProjectResolutionTest extends TestCase
{
    private ProjectFixtures $fixtures;

    /** The allowed root and a real subdirectory inside it. */
    private string $code;
    private string $sub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new ProjectFixtures();
        $this->code = $this->fixtures->plainDir('code');
        $this->sub = $this->code.'/sub';
        mkdir($this->sub, 0700, true);
        $this->allowRoots($this->code);
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_trailing_slash_is_stored_at_the_real_path(): void
    {
        $this->addAndAssertResolved($this->sub.'/', $this->sub);
    }

    #[Test]
    public function dot_and_dotdot_segments_are_stored_at_the_real_path(): void
    {
        $this->addAndAssertResolved($this->code.'/./sub/../sub', $this->sub);
    }

    #[Test]
    public function a_link_into_the_allowed_root_is_stored_at_the_real_path(): void
    {
        $link = $this->fixtures->symlink($this->code, 'link', $this->sub);

        $this->addAndAssertResolved($link, $this->sub);
    }

    /**
     * Add $submitted (as the default user) and assert it was accepted and
     * stored at $realPath: the location's path and path_hash, the project's
     * directory_name and location_key.
     */
    private function addAndAssertResolved(string $submitted, string $realPath): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $submitted]);
        $response->assertStatus(201);

        $location = DB::table('project_portfolio_locations')->first();
        $this->assertNotNull($location, 'the accepted add stores a location row');
        $this->assertSame($realPath, $location->path, 'the location is stored at the real path');
        $this->assertSame(hash('sha256', $realPath), $location->path_hash, 'path_hash is the SHA-256 of the real path');

        $project = DB::table('project_portfolio_projects')->first();
        $this->assertNotNull($project, 'the accepted add stores a project record');
        $this->assertSame(basename($realPath), $project->directory_name, 'directory_name is the basename of the real path');
        $this->assertSame(LocationKey::for(self::NODE_A, $realPath), $project->location_key, 'location_key is the key of the real path');
    }
}
