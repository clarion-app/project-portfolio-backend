<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * US1 scenario 5, FR-007: the name is trimmed, empty-after-trim is refused
 * (422), cut to 120, the directory is unchanged, and rename works whether or
 * not this node holds the project (it is a bridged field).
 */
class RenameProjectTest extends TestCase
{
    private ProjectFixtures $fixtures;

    /** The allowed root. */
    private string $code;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new ProjectFixtures();
        $this->code = $this->fixtures->plainDir('code');
        $this->allowRoots($this->code);
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function a_rename_changes_the_name_and_keeps_the_directory(): void
    {
        $user = $this->makeUser();
        $id = $this->add($user);

        $response = $this->actingAs($user)->patch($this->api('/projects/'.$id), ['name' => 'new name']);
        $response->assertStatus(200);

        $this->assertSame('new name', $response->json('name'), 'the name is changed');
        $this->assertSame('code', $response->json('directory_name'), 'the directory is unchanged');
    }

    #[Test]
    public function a_rename_trims_the_name(): void
    {
        $user = $this->makeUser();
        $id = $this->add($user);

        $response = $this->actingAs($user)->patch($this->api('/projects/'.$id), ['name' => '  padded  ']);
        $response->assertStatus(200);

        $this->assertSame('padded', $response->json('name'), 'the name is trimmed');
    }

    #[Test]
    public function an_empty_name_after_trim_is_refused(): void
    {
        $user = $this->makeUser();
        $id = $this->add($user);

        $response = $this->actingAs($user)->patch($this->api('/projects/'.$id), ['name' => '   ']);

        $response->assertStatus(422);
    }

    #[Test]
    public function a_rename_is_cut_to_120(): void
    {
        $user = $this->makeUser();
        $id = $this->add($user);

        $response = $this->actingAs($user)->patch($this->api('/projects/'.$id), ['name' => str_repeat('a', 200)]);
        $response->assertStatus(200);

        $this->assertLessThanOrEqual(120, strlen((string) $response->json('name')), 'the name is cut to 120');
    }

    #[Test]
    public function a_rename_works_when_the_project_is_not_held_here(): void
    {
        $user = $this->makeUser();
        $id = $this->add($user);

        // Drop the per-node location row: the project is held here but needs a
        // re-add. Rename is a bridged field and must still work.
        DB::table('project_portfolio_locations')->where('project_id', $id)->delete();

        $response = $this->actingAs($user)->patch($this->api('/projects/'.$id), ['name' => 'still works']);
        $response->assertStatus(200);

        $this->assertSame('still works', $response->json('name'), 'rename works without the location row');
    }

    /** Add the code directory as $user and return the project id. */
    private function add($user): string
    {
        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $response->assertStatus(201);

        return $response->json('id');
    }
}
