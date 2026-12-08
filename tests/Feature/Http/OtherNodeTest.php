<?php

namespace Tests\Feature\Http;

use ClarionApp\ProjectPortfolio\Support\LocationKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\ActionRefusals;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-N1 (first part, US4): a project viewed on a node that does not hold the
 * directory (node B, simulated with asNode()). On B the project is listed
 * with facts, `held_here` false, `node_id` = A, `location` null (no path,
 * check time or error in the body); check/pause/resume are refused 409
 * `not_on_this_node`; rename and remove are allowed; held here with no
 * location row is `needs_re_add` (and refused); `node_name` is the
 * `local_nodes` name of the holding node, null without a row and with the
 * table absent; a GET performs no write.
 */
class OtherNodeTest extends TestCase
{
    use ScanChecks;
    use ActionRefusals;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    /** Add a checked project on node A. Returns [projectId, user]. */
    private function addCheckedOnA(): array
    {
        $dir = $this->fixtures->plainDir('code');
        file_put_contents($dir.'/a.txt', 'a');
        $user = $this->makeUser();
        $id = $this->add($dir, $user);
        $this->workQueueOnce(); // checks it on node A

        return [$id, $user];
    }

    #[Test]
    public function on_another_node_the_project_is_listed_without_a_location(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        $this->asNode(self::NODE_B);

        $list = $this->actingAs($user)->get($this->api('/projects'));
        $list->assertStatus(200);
        $project = collect($list->json('data'))->firstWhere('id', $id);
        $this->assertNotNull($project, 'the project is listed on node B');
        $this->assertFalse($project['held_here'], 'held_here is false on node B');
        $this->assertSame(self::NODE_A, $project['node_id'], 'node_id is A');
        $this->assertNull($project['location'], 'location is null on node B (no path, check time or error)');
        $this->assertNotNull($project['kind'], 'the facts are present');
    }

    #[Test]
    public function on_another_node_check_pause_resume_are_refused_not_on_this_node(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        $this->asNode(self::NODE_B);

        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/check'), []),
            'not_on_this_node', null, $user->id, self::NODE_B
        );
        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'), []),
            'not_on_this_node', null, $user->id, self::NODE_B
        );
        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/resume'), []),
            'not_on_this_node', null, $user->id, self::NODE_B
        );
    }

    #[Test]
    public function on_another_node_rename_and_remove_are_allowed(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        $this->asNode(self::NODE_B);

        $rename = $this->actingAs($user)->patch($this->api('/projects/'.$id), ['name' => 'renamed']);
        $rename->assertStatus(200, $rename->getContent());
        $this->assertSame('renamed', $this->projectRow($id)['name'], 'rename is allowed on node B');

        $remove = $this->actingAs($user)->delete($this->api('/projects/'.$id));
        $remove->assertStatus(204, $remove->getContent());
        $this->assertNotNull($this->projectRow($id)['deleted_at'], 'remove is allowed on node B');
    }

    #[Test]
    public function held_here_with_no_location_row_is_needs_re_add_and_refused(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        // Delete the location row (simulating a per-node restore).
        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->delete();

        $this->asNode(self::NODE_A); // held here, but no location row

        $show = $this->actingAs($user)->get($this->api('/projects/'.$id));
        $show->assertStatus(200);
        $this->assertTrue($show->json('needs_re_add'), 'needs_re_add is true');

        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/check'), []),
            'needs_re_add', null, $user->id, self::NODE_A
        );
        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/pause'), []),
            'needs_re_add', null, $user->id, self::NODE_A
        );
        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/resume'), []),
            'needs_re_add', null, $user->id, self::NODE_A
        );
    }

    #[Test]
    public function node_name_is_the_local_nodes_name_of_the_holding_node(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        $this->asNode(self::NODE_B);

        // With a local_nodes row for A.
        DB::table('local_nodes')->insert([
            'node_id'     => self::NODE_A,
            'name'        => 'workstation',
            'backend_url' => 'http://example.test',
            'created_at'  => now()->toDateTimeString(),
            'updated_at'  => now()->toDateTimeString(),
        ]);
        $this->assertSame('workstation', $this->actingAs($user)->get($this->api('/projects/'.$id))->json('node_name'), 'node_name is the local_nodes name of A');

        // Without a row (but with the table).
        DB::table('local_nodes')->delete();
        $this->assertNull($this->actingAs($user)->get($this->api('/projects/'.$id))->json('node_name'), 'node_name is null without a row');

        // With the table absent.
        Schema::dropIfExists('local_nodes');
        $this->assertNull($this->actingAs($user)->get($this->api('/projects/'.$id))->json('node_name'), 'node_name is null with the table absent');
    }

    #[Test]
    public function a_get_performs_no_write(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        $this->asNode(self::NODE_B);

        $writes = [];
        DB::listen(function ($event) use (&$writes): void {
            if (in_array($event->type, ['Updated', 'Inserted', 'Deleted'], true)) {
                $writes[] = $event->type;
            }
        });

        $this->actingAs($user)->get($this->api('/projects'));
        $this->actingAs($user)->get($this->api('/projects/'.$id));

        $this->assertSame([], $writes, 'a GET of list and show performs no write');
    }

    // ------------------------------------------------------------------
    // Q-N1 rest (T092): a replicated stale row naming another node while this
    // node holds the stronger claim → held_here true and node_id = this node;
    // Move here with the same path refused 409 already_held_here on the holder.

    #[Test]
    public function a_stale_row_naming_another_node_while_this_node_holds_the_stronger_claim(): void
    {
        [$id, $user] = $this->addCheckedOnA();

        $row = $this->locationRow($id, self::NODE_A);
        $rowEpoch = (int) $row['holder_epoch'];

        // A stale publish: the record now names B (another node) with a lower
        // epoch than A's row. A's row is HoldsStale (the record shows an older
        // claim than the one A holds).
        DB::table('project_portfolio_projects')->where('id', $id)->update([
            'node_id'      => self::NODE_B,
            'location_key' => LocationKey::for(self::NODE_B, $this->fixtures->plainDir('code-b')),
            'holder_epoch' => $rowEpoch - 1,
        ]);

        $this->asNode(self::NODE_A);

        $show = $this->actingAs($user)->get($this->api('/projects/'.$id));
        $show->assertStatus(200);
        $this->assertTrue($show->json('held_here'), 'held_here is true (this node holds the stronger claim)');
        $this->assertSame(self::NODE_A, $show->json('node_id'), 'node_id is this node (the effective holder)');
    }

    #[Test]
    public function a_move_here_with_the_same_path_is_refused_already_held_here_on_the_holder(): void
    {
        [$id, $user] = $this->addCheckedOnA();
        $path = $this->locationRow($id, self::NODE_A)['path'];

        $this->asNode(self::NODE_A);

        $this->assertConflict(
            $this->actingAs($user)->post($this->api('/projects/'.$id.'/move'), ['path' => $path]),
            'already_held_here', $path, $user->id, self::NODE_A
        );
    }
}
