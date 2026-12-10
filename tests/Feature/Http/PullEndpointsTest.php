<?php

namespace Tests\Feature\Http;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Http\Concerns\ActionRefusals;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * `PUT projects/{id}/pulling` and `POST projects/{id}/pull`: signed in,
 * owner-scoped (another user's, a trashed and an unknown project answer
 * 404 alike), on the holding node only, a boolean `enabled`, idempotent,
 * refused for a plain directory. The resource's
 * `pull` object (null unless held here and git) and `git.diverged` (from
 * the shared figures on every node, and on the holding node also from the
 * last pull result).
 */
class PullEndpointsTest extends TestCase
{
    use ScanChecks;
    use PullJourney;
    use ActionRefusals;

    private const NOT_GIT = 'Only git repositories can be pulled.';

    private const PULL_KEYS = [
        'node_enabled', 'enabled', 'interval_minutes', 'state', 'state_message', 'result',
        'commits', 'ahead', 'behind', 'fetched_at', 'next_attempt_at', 'backing_off', 'can_pull_now',
    ];

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    #[Test]
    public function both_routes_require_sign_in(): void
    {
        $id = $this->gitProject();
        // Signed out: the add above signed its user in.
        $this->app['auth']->forgetGuards();

        $this->putJson($this->api('/projects/'.$id.'/pulling'), ['enabled' => false])->assertStatus(401);
        $this->postJson($this->api('/projects/'.$id.'/pull'))->assertStatus(401);
        $this->assertTrue((bool) $this->pullColumns($id)['pull_enabled'], 'nothing changed');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');

        // The owner, signed in, reaches both.
        $this->putPulling($id, true)->assertStatus(200);
        $this->postPullNow($id)->assertStatus(202);
    }

    #[Test]
    public function another_users_a_trashed_and_an_unknown_project_answer_404_alike(): void
    {
        $id = $this->gitProject();
        $trashed = $this->gitProject('trashed');
        $owner = $this->ownerOf($trashed);
        $this->actingAs($owner)->deleteJson($this->api('/projects/'.$trashed))->assertStatus(204);
        $other = $this->makeUser();

        foreach (['pulling' => 'putJson', 'pull' => 'postJson'] as $path => $method) {
            $body = $path === 'pulling' ? ['enabled' => false] : [];
            $theirs = $this->actingAs($other)->$method($this->api('/projects/'.$id.'/'.$path), $body);
            $gone = $this->actingAs($owner)->$method($this->api('/projects/'.$trashed.'/'.$path), $body);
            $unknown = $this->actingAs($other)->$method($this->api('/projects/'.Str::uuid().'/'.$path), $body);

            $theirs->assertStatus(404);
            $gone->assertStatus(404);
            $unknown->assertStatus(404);
        }
        $this->assertTrue((bool) $this->pullColumns($id)['pull_enabled'], 'another user changed nothing');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');

        // The owner reaches both.
        $this->putPulling($id, false)->assertStatus(200);
        $this->putPulling($id, true)->assertStatus(200);
        $this->postPullNow($id)->assertStatus(202);
    }

    #[Test]
    public function on_a_node_that_does_not_hold_it_both_are_refused_as_the_other_actions(): void
    {
        $id = $this->gitProject();
        $owner = $this->ownerOf($id);

        $this->asNode(self::NODE_B);
        $this->assertConflict($this->putPulling($id, false, $owner), 'not_on_this_node', null, $owner->id, self::NODE_B);
        $this->assertConflict($this->postPullNow($id, $owner), 'not_on_this_node', null, $owner->id, self::NODE_B);
        $this->assertNull($this->shownProject($id)['pull'], 'no pull object on a node that does not hold it');

        $this->asNode(self::NODE_A);
        $this->assertTrue((bool) $this->pullColumns($id)['pull_enabled'], 'node B changed nothing');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNotNull($this->shownProject($id)['pull'], 'the holding node shows it');

        DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->delete();
        $this->assertConflict($this->putPulling($id, false, $owner), 'needs_re_add', null, $owner->id, self::NODE_A);
        $this->assertConflict($this->postPullNow($id, $owner), 'needs_re_add', null, $owner->id, self::NODE_A);
        $this->assertNull($this->shownProject($id)['pull']);
    }

    #[Test]
    public function enabled_must_be_present_and_boolean(): void
    {
        $id = $this->gitProject();
        $owner = $this->ownerOf($id);

        $missing = $this->actingAs($owner)->putJson($this->api('/projects/'.$id.'/pulling'), []);
        $missing->assertStatus(422);
        $missing->assertJsonValidationErrors(['enabled']);
        $this->assertSame(['message', 'errors'], array_keys($missing->json()), 'Laravel\'s validation body');

        foreach (['maybe', 2, [true], null, 'off'] as $value) {
            $response = $this->putPulling($id, $value);
            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['enabled']);
        }
        $this->assertTrue((bool) $this->pullColumns($id)['pull_enabled'], 'nothing was saved');

        $this->putPulling($id, false)->assertStatus(200);
        $this->assertFalse((bool) $this->pullColumns($id)['pull_enabled'], 'premise: a boolean is saved');
    }

    #[Test]
    public function the_switch_is_idempotent_and_answers_the_project_resource(): void
    {
        $id = $this->gitProject();

        foreach ([false, false, true, true] as $enabled) {
            $response = $this->putPulling($id, $enabled);
            $response->assertStatus(200);
            $this->assertSame($id, $response->json('id'), 'the Project resource');
            $pull = $response->json('pull');
            $this->assertSame(self::PULL_KEYS, array_keys($pull), 'the pull object has exactly its keys, in order');
            $this->assertSame($enabled, $pull['enabled']);
            $this->assertTrue($pull['node_enabled']);
            $this->assertSame(60, $pull['interval_minutes']);
            $this->assertSame($enabled ? 'never' : 'off', $pull['state']);
            $this->assertSame(
                $enabled ? 'Not pulled yet. The first pull is due within the pull interval.' : 'Pulling is switched off for this project on this node.',
                $pull['state_message'],
            );
            $this->assertNull($pull['result']);
            $this->assertFalse($pull['backing_off']);
            $this->assertSame($enabled, $pull['can_pull_now']);
            $this->assertSame($enabled, (bool) $this->pullColumns($id)['pull_enabled']);
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'switching queues nothing');
    }

    #[Test]
    public function a_plain_project_is_refused_not_git_and_has_no_pull_object(): void
    {
        $dir = $this->repos->root().'/plain';
        mkdir($dir);
        file_put_contents($dir.'/notes.txt', "plain\n");
        $id = $this->addPullRepo($this->repos, $dir);
        $this->assertSame('plain', $this->projectRow($id)['kind'], 'premise: a plain project');

        foreach ([$this->putPulling($id, false), $this->putPulling($id, true), $this->postPullNow($id)] as $response) {
            $response->assertStatus(409);
            $response->assertExactJson(['reason' => 'not_git', 'message' => self::NOT_GIT]);
        }
        $this->assertSame(0, DB::table('jobs')->count());
        $shown = $this->shownProject($id);
        $this->assertArrayHasKey('pull', $shown);
        $this->assertNull($shown['pull']);
        $this->assertNull($shown['git']);
    }

    #[Test]
    public function diverged_shared_figures_mark_the_project_on_every_node(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $id = $this->addPullRepo($this->repos, $dir);

        $this->repos->builder()->commit($dir, 'A local commit');
        $this->repos->pushCommits($pusher, 2);
        $this->userFetches($dir);
        $this->scanAt(null, $id);
        $row = $this->projectRow($id);
        $this->assertSame([1, 2], [(int) $row['git_ahead'], (int) $row['git_behind']], 'premise: the shared figures say ahead 1, behind 2');

        $this->assertTrue($this->diverged($id), 'on the holding node');
        $this->asNode(self::NODE_B);
        $this->assertTrue($this->diverged($id), 'on another node');
    }

    #[Test]
    public function only_behind_or_unknown_figures_are_not_diverged(): void
    {
        $bare = $this->repos->bareRemote();
        $behindDir = $this->repos->clone($bare, 'behind');
        $behind = $this->addPullRepo($this->repos, $behindDir);
        $this->repos->pushCommits($this->repos->pusher($bare), 1);
        $this->userFetches($behindDir);

        $aheadDir = $this->repos->clone($bare, 'ahead');
        $ahead = $this->addPullRepo($this->repos, $aheadDir);
        $this->repos->builder()->commit($aheadDir, 'Not pushed');

        $solo = $this->addPullRepo($this->repos, $this->repos->builder()->repo('solo'));

        $this->scanAt(null, $behind, $ahead, $solo);
        $this->assertSame([0, 1], [(int) $this->projectRow($behind)['git_ahead'], (int) $this->projectRow($behind)['git_behind']], 'premise: only behind');
        $this->assertSame(1, (int) $this->projectRow($ahead)['git_ahead'], 'premise: only ahead');
        $this->assertNull($this->projectRow($solo)['git_behind'], 'premise: no upstream, no figures');

        foreach ([self::NODE_A, self::NODE_B] as $node) {
            $this->asNode($node);
            foreach ([$behind, $ahead, $solo] as $id) {
                $this->assertFalse($this->diverged($id), "not diverged on {$node}");
            }
        }
    }

    #[Test]
    public function a_diverged_pull_result_marks_it_on_the_holding_node_only_while_the_shared_figures_still_read_0(): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->repos->builder()->commit($dir, 'A local commit');
        $this->repos->pushCommits($this->repos->pusher($bare), 3);

        $this->firstPull();
        $this->assertSame('diverged', $this->pullColumns($id)['pull_result'], 'premise: the pull found it diverged');
        $row = $this->projectRow($id);
        $this->assertSame([0, 0], [(int) $row['git_ahead'], (int) $row['git_behind']], 'premise: the shared figures still read 0');

        $this->assertTrue($this->diverged($id), 'the holding node knows from its last pull');
        $shown = $this->shownProject($id);
        $this->assertSame('diverged', $shown['pull']['state']);
        $this->assertSame(1, $shown['pull']['ahead']);
        $this->assertSame(3, $shown['pull']['behind']);

        $this->asNode(self::NODE_B);
        $this->assertFalse($this->diverged($id), 'another node goes by the shared figures');
    }

    #[Test]
    public function the_routes_are_named_as_the_api_names_them(): void
    {
        $pulling = Route::getRoutes()->getByName('projectPortfolio.projects.pulling');
        $pull = Route::getRoutes()->getByName('projectPortfolio.projects.pull');

        $this->assertNotNull($pulling, 'projectPortfolio.projects.pulling');
        $this->assertNotNull($pull, 'projectPortfolio.projects.pull');
        $this->assertSame('api/clarion-app/project-portfolio/projects/{id}/pulling', $pulling->uri());
        $this->assertSame('api/clarion-app/project-portfolio/projects/{id}/pull', $pull->uri());
        $this->assertContains('PUT', $pulling->methods());
        $this->assertContains('POST', $pull->methods());
        $this->assertContains('auth:api', $pulling->gatherMiddleware());
        $this->assertContains('auth:api', $pull->gatherMiddleware());
    }

    // ------------------------------------------------------------------

    /** A clone of a fresh bare remote, added and checked. Returns the project id. */
    private function gitProject(string $name = 'clone'): string
    {
        $bare = $this->repos->bareRemote('remote-'.$name);

        return $this->addPullRepo($this->repos, $this->repos->clone($bare, $name));
    }

    /** `git.diverged` of the shown project (the key must be there). */
    private function diverged(string $id): mixed
    {
        $git = $this->shownProject($id)['git'];
        $this->assertIsArray($git, 'a git project');
        $this->assertArrayHasKey('diverged', $git, 'git.diverged is in the resource');

        return $git['diverged'];
    }

    /** The user's own fetch, with plain git, so the scan sees the remote's commits. */
    private function userFetches(string $dir): void
    {
        $fetch = $this->repos->plainGit($dir, ['fetch', '-q', 'origin']);
        $this->assertSame(0, $fetch->getExitCode(), 'premise: the user\'s fetch: '.$fetch->getErrorOutput());
    }
}
