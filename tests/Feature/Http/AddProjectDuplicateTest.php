<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\AddRefusals;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-A3: the duplicate rule is node-wide — the same directory added by a
 * second user, or by the same user through another spelling, is refused
 * `already_added`; a directory inside an added project is accepted as a
 * separate, independent project (US1 scenario 6).
 */
class AddProjectDuplicateTest extends TestCase
{
    use AddRefusals;

    private ProjectFixtures $fixtures;

    /** The allowed root (an added project) and a nested directory inside it. */
    private string $alpha;
    private string $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new ProjectFixtures();
        $this->alpha = $this->fixtures->plainDir('alpha');
        $this->beta = $this->alpha.'/packages/beta';
        mkdir($this->beta, 0700, true);
        $this->allowRoots($this->alpha);
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function the_same_directory_added_by_a_second_user_is_refused(): void
    {
        $first = $this->makeUser();
        $second = $this->makeUser();

        $this->actingAs($first)->post($this->api('/projects'), ['path' => $this->alpha])->assertStatus(201);

        $response = $this->actingAs($second)->post($this->api('/projects'), ['path' => $this->alpha]);

        $this->assertRefusal($response, 'already_added', $this->alpha, $second->id, self::NODE_A);
        // The refusal created nothing: still one project, one location, one job.
        $this->assertNothingCreated(null, 1, 1, 1);
    }

    #[Test]
    public function the_same_directory_added_through_another_spelling_is_refused(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->alpha])->assertStatus(201);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->alpha.'/']);

        $this->assertRefusal($response, 'already_added', $this->alpha, $user->id, self::NODE_A);
        $this->assertNothingCreated(null, 1, 1, 1);
    }

    #[Test]
    public function a_nested_directory_is_accepted_as_a_separate_project(): void
    {
        $user = $this->makeUser();

        $first = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->alpha]);
        $first->assertStatus(201);
        $firstId = $first->json('id');

        $second = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->beta]);
        $second->assertStatus(201);
        $secondId = $second->json('id');

        $this->assertNotSame($firstId, $secondId, 'the nested directory is a separate project');
        $this->assertSame(2, DB::table('project_portfolio_projects')->count(), 'two projects are stored');
        $this->assertSame(2, DB::table('project_portfolio_locations')->count(), 'two location rows are stored');
        $this->assertSame(2, DB::table('jobs')->count(), 'each accepted add queues a check');
    }
}
