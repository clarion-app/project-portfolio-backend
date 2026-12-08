<?php

namespace Tests\Feature\Http;

use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\AddRefusals;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-A4 (adopt half): with the per-node location row gone (a per-node restore),
 * adding the same path adopts the live record that names this node at that
 * location_key and belongs to the user — same id, name and facts, and the
 * location row is recreated with the record's holder_epoch. A live record with
 * that key owned by another user is refused already_added.
 */
class ReAddTest extends TestCase
{
    use AddRefusals;

    private ProjectFixtures $fixtures;

    /** The allowed root (the path being re-added). */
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
    public function a_re_add_adopts_the_live_record_and_recreates_the_location(): void
    {
        $user = $this->makeUser();
        $epoch = 1767744000000;

        $projectId = $this->seedProjectOnly([
            'user_id'          => $user->id,
            'node_id'          => self::NODE_A,
            'location_key'     => LocationKey::for(self::NODE_A, $this->code),
            'holder_epoch'     => $epoch,
            'name'             => 'adopted-name',
            'directory_name'   => 'code',
            'kind'             => 'git',
            'first_seen_at'    => '2026-12-01T09:00:00Z',
            'last_change_at'   => '2026-12-05T09:00:00Z',
        ]);

        $this->assertNull(
            DB::table('project_portfolio_locations')->first(),
            'the per-node location row is gone (the restore scenario)'
        );

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $response->assertStatus(201);

        $this->assertSame($projectId, $response->json('id'), 'the re-add adopts the live record (same id)');

        $project = DB::table('project_portfolio_projects')->where('id', $projectId)->first();
        $this->assertSame('adopted-name', $project->name, 'the name is kept');
        $this->assertSame('git', $project->kind, 'the facts are kept');
        $this->assertSame('2026-12-05 09:00:00', $project->last_change_at, 'last_change_at is kept');

        $location = DB::table('project_portfolio_locations')->where('project_id', $projectId)->first();
        $this->assertNotNull($location, 'the location row is recreated');
        $this->assertSame($epoch, (int) $location->holder_epoch, 'the location row uses the record holder_epoch');
    }

    #[Test]
    public function a_re_add_of_a_record_owned_by_another_user_is_refused(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $this->seedProjectOnly([
            'user_id'          => $owner->id,
            'node_id'          => self::NODE_A,
            'location_key'     => LocationKey::for(self::NODE_A, $this->code),
            'holder_epoch'     => 1767744000000,
            'name'             => 'someone-elses',
            'directory_name'   => 'code',
            'kind'             => 'plain',
            'first_seen_at'    => '2026-12-01T09:00:00Z',
        ]);

        $bridge = $this->enableRecordingBridge();

        $response = $this->actingAs($other)->post($this->api('/projects'), ['path' => $this->code]);

        $this->assertRefusal($response, 'already_added', $this->code, $other->id, self::NODE_A);
        $this->assertNothingCreated($bridge, 1, 0, 0);
    }

    #[Test]
    public function a_re_add_right_after_a_removal_is_a_new_project_and_the_trashed_record_stays_trashed(): void
    {
        $user = $this->makeUser();

        // Add and check.
        $add = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $add->assertStatus(201, $add->getContent());
        $removedId = (string) $add->json('id');
        $this->workQueueOnce(); // the add's check

        // Remove.
        $this->actingAs($user)->delete($this->api('/projects/'.$removedId))->assertStatus(204);

        // Re-add the same path.
        $reAdd = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $reAdd->assertStatus(201, $reAdd->getContent());
        $newId = (string) $reAdd->json('id');

        $this->assertNotSame($removedId, $newId, 'the re-add is a new project (a new random id)');

        $trashed = DB::table('project_portfolio_projects')->where('id', $removedId)->first();
        $this->assertNotNull($trashed, 'the trashed record still exists');
        $this->assertNotNull($trashed->deleted_at, 'the trashed record stays trashed (never restored)');
    }

    /**
     * Insert a live project record (no location row) with the given attributes
     * (plus the bridge/timestamp columns). Returns the project id.
     */
    private function seedProjectOnly(array $attributes): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();

        DB::table('project_portfolio_projects')->insert($attributes + [
            'id'         => $id,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ]);

        return $id;
    }
}
