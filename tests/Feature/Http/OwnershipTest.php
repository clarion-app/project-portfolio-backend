<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\AddRefusals;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-O1 (the routes that exist now): another user's project is absent from the
 * list and 404 on show and rename, identical to an unknown id; every route
 * requires auth:api.
 */
class OwnershipTest extends TestCase
{
    use AddRefusals;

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
    public function another_users_project_is_absent_from_the_list(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $projectId = $this->seedAdded($this->code, $owner->id);

        $response = $this->actingAs($other)->get($this->api('/projects'));
        $response->assertStatus(200);

        $ids = array_column($response->json('data'), 'id');
        $this->assertNotContains($projectId, $ids, 'another user\'s project is absent from the list');
    }

    #[Test]
    public function another_users_project_is_404_on_show_identical_to_an_unknown_id(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $projectId = $this->seedAdded($this->code, $owner->id);

        $theirs = $this->actingAs($other)->get($this->api('/projects/'.$projectId));
        $unknown = $this->actingAs($other)->get($this->api('/projects/'.Str::uuid()));

        $theirs->assertStatus(404);
        $unknown->assertStatus(404);
        $this->assertSame($theirs->status(), $unknown->status(), 'another user\'s project is 404, identical to an unknown id');
    }

    #[Test]
    public function another_users_project_is_404_on_rename_identical_to_an_unknown_id(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $projectId = $this->seedAdded($this->code, $owner->id);

        $theirs = $this->actingAs($other)->patch($this->api('/projects/'.$projectId), ['name' => 'x']);
        $unknown = $this->actingAs($other)->patch($this->api('/projects/'.Str::uuid()), ['name' => 'x']);

        $theirs->assertStatus(404);
        $unknown->assertStatus(404);
        $this->assertSame($theirs->status(), $unknown->status(), 'another user\'s project is 404, identical to an unknown id');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function actionRoutes(): array
    {
        return [
            'check'  => ['check', 'post'],
            'pause'  => ['pause', 'post'],
            'resume' => ['resume', 'post'],
            'remove' => ['remove', 'delete'],
            'move'   => ['move', 'post'],
        ];
    }

    #[DataProvider('actionRoutes')]
    #[Test]
    public function another_users_project_is_404_on_every_action_identical_to_an_unknown_id(string $label, string $method): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $projectId = $this->seedAdded($this->code, $owner->id);

        // The remove is `DELETE /projects/{id}` (T084); the others are
        // `POST /projects/{id}/check|pause|resume`.
        $theirsPath = $label === 'remove' ? '/projects/'.$projectId : '/projects/'.$projectId.'/'.$label;
        $unknownPath = $label === 'remove' ? '/projects/'.Str::uuid() : '/projects/'.Str::uuid().'/'.$label;

        // The move's request rule and node id come before the lookup (the
        // add order), so it carries a valid path to reach the 404.
        $body = $label === 'move' ? ['path' => $this->code] : [];
        $theirs = $this->actingAs($other)->$method($this->api($theirsPath), $body);
        $unknown = $this->actingAs($other)->$method($this->api($unknownPath), $body);

        $theirs->assertStatus(404);
        $unknown->assertStatus(404);
        $this->assertSame($theirs->status(), $unknown->status(), "another user's project is 404 on {$label}, identical to an unknown id");
    }

    /** @return array<string, array{0: string}> */
    public static function routes(): array
    {
        return [
            'list'   => ['list'],
            'add'    => ['add'],
            'show'   => ['show'],
            'rename' => ['rename'],
            'move'   => ['move'],
        ];
    }

    #[DataProvider('routes')]
    #[Test]
    public function every_route_requires_authentication(string $label): void
    {
        $response = match ($label) {
            'list'   => $this->get($this->api('/projects')),
            'add'    => $this->post($this->api('/projects'), ['path' => '/some/path']),
            'show'   => $this->get($this->api('/projects/'.Str::uuid())),
            'rename' => $this->patch($this->api('/projects/'.Str::uuid()), ['name' => 'x']),
            'move'   => $this->post($this->api('/projects/'.Str::uuid().'/move'), ['path' => '/some/path']),
        };

        $response->assertStatus(401);
    }
}
