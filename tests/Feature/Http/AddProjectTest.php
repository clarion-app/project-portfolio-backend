<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * An accepted add answers 201 with the ProjectResource (exactly the API's
 * keys), defaults the name to the directory name, sets first_seen_at and
 * holder_epoch, and queues one CheckProjectJob; GET /projects returns data and
 * meta (adding_enabled), and GET /projects/{id} returns the resource.
 */
class AddProjectTest extends TestCase
{
    /** The top-level keys of the ProjectResource, exactly as the API answers them. */
    private const RESOURCE_KEYS = [
        'id', 'name', 'directory_name', 'kind', 'languages', 'manifest',
        'activity_state', 'at_risk', 'paused', 'missing', 'first_seen_at',
        'last_change_at', 'git', 'plain', 'file_count', 'file_count_capped',
        'node_id', 'node_name', 'held_here', 'needs_re_add', 'location',
        'description', 'latest_change_note', 'summary_pending', 'summary_pending_reason',
        'pull',
    ];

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

    #[After]
    protected function clearFrozenTime(): void
    {
        Carbon::setTestNow();
    }

    #[Test]
    public function an_accepted_add_returns_the_project_resource(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $response->assertStatus(201);

        $body = $response->json();
        $this->assertNotNull($body, 'the 201 body is a JSON object');
        $this->assertSame(self::RESOURCE_KEYS, array_keys($body), 'the body has exactly the API keys');

        $this->assertTrue($body['held_here'], 'held_here is true on the holding node');
        $this->assertSame(self::NODE_A, $body['node_id'], 'node_id is this node');
        $this->assertNull($body['node_name'], 'node_name is null without a local_nodes row');
        $this->assertFalse($body['needs_re_add'], 'needs_re_add is false');
        $this->assertNull($body['activity_state'], 'activity_state is null before the first check');
        $this->assertSame([], $body['languages'], 'languages is an empty list before the first check (API: always an array; the screens call .length on it)');

        $location = $body['location'];
        $this->assertNotNull($location, 'the location object is present when held here');
        $this->assertSame(realpath($this->code), $location['path'], 'the location path is the real path');
        $this->assertNotNull($location['next_check_at'], 'next_check_at is now (due now)');
        $this->assertNotNull($location['check_requested_at'], 'check_requested_at is now');
        $this->assertFalse($location['checking'], 'checking is false');
        $this->assertNull($location['error'], 'error is null');

        $this->assertArrayNotHasKey('location_key', $body, 'location_key is never in the resource');
        $this->assertArrayNotHasKey('holder_epoch', $body, 'holder_epoch is never in the resource');
    }

    #[Test]
    public function the_name_defaults_to_the_directory_name(): void
    {
        $user = $this->makeUser();
        $dir = $this->fixtures->plainDir('alpha');
        $this->allowRoots($dir);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $dir]);
        $response->assertStatus(201);

        $this->assertSame('alpha', $response->json('name'), 'the name defaults to the directory name');
    }

    #[Test]
    public function first_seen_at_is_set_and_holder_epoch_is_next_of_null(): void
    {
        $now = Carbon::parse('2026-12-08T10:00:00Z');
        Carbon::setTestNow($now);
        $user = $this->makeUser();

        $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code])->assertStatus(201);

        $project = DB::table('project_portfolio_projects')->first();
        $this->assertNotNull($project, 'the add stores a project record');
        $this->assertNotNull($project->first_seen_at, 'first_seen_at is set');
        $this->assertSame($now->getTimestampMs(), (int) $project->holder_epoch, 'holder_epoch is HolderEpoch::next(null)');
    }

    #[Test]
    public function one_check_job_is_queued(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code])->assertStatus(201);

        $jobs = DB::table('jobs')->get();
        $this->assertCount(1, $jobs, 'one job is queued');
        $this->assertStringContainsString(
            'CheckProjectJob',
            (string) $jobs[0]->payload,
            'the queued job is a CheckProjectJob'
        );
    }

    #[Test]
    public function the_list_returns_data_and_meta(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code])->assertStatus(201);

        $response = $this->actingAs($user)->get($this->api('/projects'));
        $response->assertStatus(200);

        $this->assertIsArray($response->json('data'), 'data is an array');
        $this->assertCount(1, $response->json('data'), 'the added project is listed');
        $this->assertSame(self::NODE_A, $response->json('meta.node_id'), 'meta.node_id is this node');
        $this->assertTrue($response->json('meta.adding_enabled'), 'adding_enabled is true with a node id and a root');
    }

    #[Test]
    public function the_list_meta_adding_enabled_is_false_with_no_roots(): void
    {
        $user = $this->makeUser();
        $this->allowRoots(); // clear

        $response = $this->actingAs($user)->get($this->api('/projects'));
        $response->assertStatus(200);

        $this->assertFalse($response->json('meta.adding_enabled'), 'adding_enabled is false with no roots');
    }

    #[Test]
    public function the_list_meta_adding_enabled_is_false_with_no_node_id(): void
    {
        $user = $this->makeUser();
        $this->asNode('');

        $response = $this->actingAs($user)->get($this->api('/projects'));
        $response->assertStatus(200);

        $this->assertFalse($response->json('meta.adding_enabled'), 'adding_enabled is false with no node id');
    }

    #[Test]
    public function the_show_returns_the_resource(): void
    {
        $user = $this->makeUser();
        $add = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $add->assertStatus(201);
        $id = $add->json('id');

        $response = $this->actingAs($user)->get($this->api('/projects/'.$id));
        $response->assertStatus(200);
        $this->assertSame($id, $response->json('id'), 'the show returns the added project');
    }

    #[Test]
    public function the_list_is_ordered_by_last_change_at_desc(): void
    {
        $user = $this->makeUser();
        $a = $this->fixtures->plainDir('aaa');
        $b = $this->fixtures->plainDir('bbb');
        $this->allowRoots($a, $b);

        $addA = $this->actingAs($user)->post($this->api('/projects'), ['path' => $a]);
        $addA->assertStatus(201);
        $addB = $this->actingAs($user)->post($this->api('/projects'), ['path' => $b]);
        $addB->assertStatus(201);

        // Give the two projects distinct last_change_at so the order is defined.
        DB::table('project_portfolio_projects')->where('id', $addA->json('id'))->update(['last_change_at' => '2026-12-08 10:00:00']);
        DB::table('project_portfolio_projects')->where('id', $addB->json('id'))->update(['last_change_at' => '2026-12-01 10:00:00']);

        $response = $this->actingAs($user)->get($this->api('/projects'));
        $response->assertStatus(200);

        $ids = array_column($response->json('data'), 'id');
        $this->assertSame([$addA->json('id'), $addB->json('id')], $ids, 'data is ordered by last_change_at desc');
    }

    #[Test]
    public function node_name_is_the_local_node_name_when_a_row_exists(): void
    {
        $user = $this->makeUser();
        DB::table('local_nodes')->insert([
            'node_id'      => self::NODE_A,
            'name'         => 'workstation',
            'backend_url'  => 'https://node-a.example.test',
            'created_at'   => now()->toDateTimeString(),
            'updated_at'   => now()->toDateTimeString(),
        ]);

        $response = $this->actingAs($user)->post($this->api('/projects'), ['path' => $this->code]);
        $response->assertStatus(201);

        $this->assertSame('workstation', $response->json('node_name'), 'node_name is the local node name');
    }
}
