<?php

namespace Tests\Support;

use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Scan\ScanClaims;
use ClarionApp\ProjectPortfolio\Settings\LocationRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * Builds the saved state tests/Fixtures/upgrade/saved-state.json records,
 * through the package's own paths, ending with the clock at the capture
 * instant: the fixture generator dumps what it leaves, and the read-back
 * test builds it again natively to compare what the scheduled commands do
 * with it against what they do with the rows Laravel 11 stored.
 *
 * Over 30 hours before the capture instant, against real git repositories
 * (local bare remotes, fixed author and dates) and a stand-in model server:
 *
 * - scan: locations due (every one not checked in the last scan
 *   interval), one whose claim was taken and never released (a run that
 *   died; ScanClaims::claim() is the scan's own claim), one whose check
 *   fails and was last checked five minutes before (its next check is
 *   one interval later), and one paused over HTTP;
 * - pull: one pulled 70 minutes before (due again), one whose remote
 *   cannot be reached (in its back-off), one interrupted while it
 *   updated (git's index lock held past the update limit, the suite's
 *   git-lock-on-merge wrapper), and one queued under a token whose job
 *   was lost (its queue row deleted);
 * - analysis: a lane that backed off after a server failure five hours
 *   before and whose last queued job was lost 20 minutes before, ledger
 *   rows 30 hours old and 3 hours old, a project whose README (description
 *   material) changed after its description, and a plain project owed a note (its listing
 *   and starting point set by its first check);
 * - a model test queued 30 minutes before whose job was lost, and one
 *   that succeeded;
 * - node settings saved on this node, and an allowed-location list
 *   saved as [] on node B.
 *
 * The directories are built from a recipe (see UpgradeRepositories) at
 * $root. A class using this trait also uses
 * Tests\Feature\Describe\Concerns\DescribeJourney and
 * Tests\Feature\Scan\Concerns\ScanChecks, and stops the stand-ins, removes
 * $root and the wrapper control files listed in $controls when done.
 */
trait SavedStateJourney
{
    /**
     * Builds the saved state under $root. Returns the configuration set, the
     * whole recipe (the initial directories, the changes made on the way and
     * what the package's paths left), the project ids by name, the stand-in
     * and its server, the owner and the two model testers.
     *
     * @param list<string> $controls wrapper control files written, removed by the caller
     * @return array{config: array<string, mixed>, recipe: list<list<mixed>>, ids: array<string, string>, standIn: ModelStandIn, server: \ClarionApp\LlmClient\Models\Server, owner: User, succeeded: User, abandoned: User}
     */
    protected function buildSavedState(string $root, array &$controls): array
    {
        $capture = UpgradeFixtures::captureInstant();
        $at = static fn (int $minutes): Carbon => $capture->copy()->subMinutes($minutes);
        $config = [
            'project-portfolio.allowed_roots'      => $root.'/projects',
            'project-portfolio.pull_use_ssh_agent' => false,
            'project-portfolio.pull_home'          => $root.'/pull-home',
        ];
        config($config);

        $recipe = self::savedStateDirectories();
        UpgradeRepositories::build($root, $recipe);
        $changes = [];
        $change = static function (array $steps) use ($root, &$changes): void {
            UpgradeRepositories::apply($root, $steps);
            array_push($changes, ...$steps);
        };
        $dir = static fn (string $name): string => $root.'/projects/'.$name;

        // 30 hours before: this node's settings saved, node B's list saved
        // as [], the analysis model chosen, a first project described.
        Carbon::setTestNow($at(30 * 60));
        $owner = $this->makeUser(['name' => 'Fixture Owner', 'email' => 'owner@example.test']);
        $this->actingAs($owner)->postJson($this->api('/settings/node/allowed-locations'), ['path' => $root.'/extra'])->assertStatus(200);
        foreach (['scan_interval_minutes' => 20, 'pull_interval_minutes' => 60, 'requests_per_run' => 20, 'requests_per_day' => 50, 'pull_enabled' => true] as $setting => $value) {
            $this->actingAs($owner)->putJson($this->api('/settings/node/'.$setting), ['value' => $value])->assertStatus(200);
        }
        $this->asNode(self::NODE_B);
        $this->actingAs($owner)->deleteJson($this->api('/settings/node/allowed-locations/'.LocationRules::key($root.'/projects')))->assertStatus(200);
        $this->asNode(self::NODE_A);
        $this->assertSame('[]', DB::table('project_portfolio_node_settings')->where('node_id', self::NODE_B)->value('allowed_locations'), 'premise: node B\'s list is saved as []');

        [$standIn, $server] = $this->chosenStandIn([], 'model-one', ['model-one'], 'Stand-in server');
        $early = $this->addAndCheck($dir('early'), $owner);
        $this->assertSame('queued', $this->describeAndWork(), 'premise: the first run was queued');
        $this->assertNotNull($this->projectRow($early)['description'], 'premise: the early project was described');

        // 5 hours before: the early project changes and the model server
        // fails its next request, so the lane backs off.
        Carbon::setTestNow($at(5 * 60));
        $change([
            ['file', 'projects/early/CHANGES.md', "Changed.\n"],
            ['git', 'projects/early', ['add', '-A']],
            ['git', 'projects/early', ['commit', '-q', '-m', 'Second change']],
        ]);
        $this->runScan();
        $standIn->script(ModelStandIn::status(500), ModelStandIn::ok());
        $this->describeAndWork();
        $lane = (array) DB::table('project_portfolio_describe_lanes')->where('node_id', self::NODE_A)->first();
        $this->assertNotNull($lane['backoff_until'], 'premise: the lane backed off after the server failure');

        // 3 hours before: the other projects added and checked, then a run
        // describes what it can.
        Carbon::setTestNow($at(3 * 60));
        $ids = [];
        foreach (['scan-due', 'scan-claimed', 'scan-failing', 'scan-paused', 'pull-due', 'pull-unreachable', 'pull-interrupted', 'pull-lost', 'description-due', 'note-due'] as $name) {
            $ids[$name] = $this->add($dir($name), $owner);
        }
        $ids['early'] = $early;
        $this->workUntilEmpty();
        $this->actingAs($owner)->postJson($this->api('/projects/'.$ids['scan-paused'].'/pause'))->assertStatus(200);
        $this->describeAndWork();
        $this->assertNotNull($this->projectRow($ids['description-due'])['description'], 'premise: the project later due for a description was described');
        $this->assertNotNull($this->locationRow($ids['note-due'])['note_base_fingerprint'], 'premise: the plain project has a note starting point');

        // 2 hours before: two projects change and a sweep sees it. The
        // description-due project's README changes, which is description
        // material, so it is owed a new description (and a note).
        Carbon::setTestNow($at(2 * 60));
        $change([
            ['file', 'projects/description-due/README.md', "# description-due\n\nA project named description-due, now with more.\n"],
            ['file', 'projects/description-due/src/more.php', "<?php\n\nfunction more() {}\n"],
            ['git', 'projects/description-due', ['add', '-A']],
            ['git', 'projects/description-due', ['commit', '-q', '-m', 'Add more']],
            ['file', 'projects/note-due/notes/second.md', "A second note.\n"],
        ]);
        $this->runScan();
        $this->assertNotNull($this->locationRow($ids['note-due'])['note_owed_since'], 'premise: the plain project is owed a note');
        $this->assertNotSame(
            $this->projectRow($ids['description-due'])['description_fingerprint'],
            $this->locationRow($ids['description-due'])['material_fingerprint'],
            'premise: the description-due project\'s material changed since its description',
        );

        // Pulls, each asked for over HTTP and its job worked.
        Carbon::setTestNow($at(70));
        $this->actingAs($owner)->postJson($this->api('/projects/'.$ids['pull-due'].'/pull'))->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertNotNull($this->locationRow($ids['pull-due'])['pull_result'], 'premise: the due project was pulled');

        Carbon::setTestNow($at(50));
        $control = '/tmp/pp-git-lock-on-merge-'.substr(hash('sha256', $dir('pull-interrupted')), 0, 20).'.ctl';
        $controls[] = $control;
        file_put_contents($control, "30\n");
        config([
            'project-portfolio.git_binary'          => __DIR__.'/bin/git-lock-on-merge',
            'project-portfolio.pull_update_seconds' => 2,
        ]);
        $this->actingAs($owner)->postJson($this->api('/projects/'.$ids['pull-interrupted'].'/pull'))->assertStatus(202);
        $this->workUntilEmpty();
        config(['project-portfolio.git_binary' => 'git', 'project-portfolio.pull_update_seconds' => 15]);
        @unlink($control);
        $interrupted = $this->locationRow($ids['pull-interrupted']);
        $this->assertSame('interrupted', $interrupted['pull_result'], 'premise: the update was interrupted');
        $this->assertNotNull($interrupted['pull_update_from'], 'premise: from is kept');
        $this->assertNotNull($interrupted['pull_update_to'], 'premise: to is kept');

        Carbon::setTestNow($at(40));
        $succeeded = $this->makeUser(['name' => 'Fixture Tester succeeded', 'email' => 'tester-succeeded@example.test']);
        $this->requestSavedStateModelTest($succeeded, (string) $server->id, 'model-one');
        $this->workUntilEmpty();

        Carbon::setTestNow($at(30));
        $this->actingAs($owner)->postJson($this->api('/projects/'.$ids['pull-unreachable'].'/pull'))->assertStatus(202);
        $this->workUntilEmpty();
        $this->assertSame('unreachable', $this->locationRow($ids['pull-unreachable'])['pull_result'], 'premise: the remote cannot be reached');
        $this->assertNotNull(ScanClaims::claim(self::NODE_A, $ids['scan-claimed']), 'premise: the claim was taken');
        $abandoned = $this->makeUser(['name' => 'Fixture Tester abandoned', 'email' => 'tester-abandoned@example.test']);
        $this->requestSavedStateModelTest($abandoned, (string) $server->id, 'model-one');
        $this->assertSame(1, DB::table('jobs')->delete(), 'premise: the model test\'s job is lost');

        Carbon::setTestNow($at(20));
        $this->assertSame('queued', $this->describe(), 'premise: the sweep queued a job');
        $this->assertSame(1, DB::table('jobs')->delete(), 'premise: the describe job is lost');

        Carbon::setTestNow($at(10));
        $this->actingAs($owner)->postJson($this->api('/projects/'.$ids['pull-lost'].'/pull'))->assertStatus(202);
        $this->assertSame(1, DB::table('jobs')->delete(), 'premise: the pull job is lost');

        Carbon::setTestNow($at(5));
        $this->actingAs($owner)->postJson($this->api('/projects/'.$ids['scan-failing'].'/check'))->assertStatus(202);
        $this->workUntilEmpty();
        $failing = $this->locationRow($ids['scan-failing']);
        $this->assertNotNull($failing['error_code'], 'premise: the failing project\'s check failed');

        Carbon::setTestNow($capture);
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing is left on the queue');

        return [
            'config'    => $config,
            'recipe'    => array_merge($recipe, $changes, self::savedStateAfterPaths()),
            'ids'       => $ids,
            'standIn'   => $standIn,
            'server'    => $server,
            'owner'     => $owner,
            'succeeded' => $succeeded,
            'abandoned' => $abandoned,
        ];
    }

    /**
     * The directories the saved state starts from: the pull runner's home, an
     * extra allowed location holding a seed repository and its bare remote
     * (a pull's remote must lie inside the allowed locations) with one more
     * commit pushed by a second clone, and the projects (git ones
     * cloned from the remote, a git one whose .git names no repository, a
     * plain one). The changes made later are appended by the capture.
     *
     * @return list<list<mixed>>
     */
    protected static function savedStateDirectories(): array
    {
        $git = static fn (string $name): array => [
            ['dir', "projects/{$name}"],
            ['git', "projects/{$name}", ['init', '-q', '-b', 'main']],
            ['file', "projects/{$name}/README.md", "# {$name}\n\nA project named {$name}.\n"],
            ['file', "projects/{$name}/src/main.php", "<?php\n\necho '{$name}';\n"],
            ['git', "projects/{$name}", ['add', '-A']],
            ['git', "projects/{$name}", ['commit', '-q', '-m', "Start {$name}"]],
        ];
        $clone = static fn (string $name): array => [
            ['git', 'projects', ['clone', '-q', '--no-hardlinks', '{root}/extra/remote.git', $name]],
        ];

        return array_merge(
            [
                ['dir', 'pull-home/.config/git'],
                ['file', 'pull-home/.gitconfig', ''],
                ['dir', 'extra'],
                ['dir', 'projects'],
                ['dir', 'extra/seed'],
                ['git', 'extra/seed', ['init', '-q', '-b', 'main']],
                ['file', 'extra/seed/README.md', "# Remote\n\nThe shared remote.\n"],
                ['git', 'extra/seed', ['add', '-A']],
                ['git', 'extra/seed', ['commit', '-q', '-m', 'Remote start']],
                ['git', 'extra', ['clone', '-q', '--bare', '--no-hardlinks', '{root}/extra/seed', 'remote.git']],
            ],
            $git('early'),
            $git('scan-due'),
            $git('scan-claimed'),
            [
                ['dir', 'projects/scan-failing'],
                ['file', 'projects/scan-failing/.git', "gitdir: /nonexistent/project-portfolio-upgrade-fixture\n"],
                ['file', 'projects/scan-failing/README.md', "# scan-failing\n"],
            ],
            $git('scan-paused'),
            $clone('pull-due'),
            $clone('pull-unreachable'),
            [['git', 'projects/pull-unreachable', ['config', 'remote.origin.url', 'http://127.0.0.1:9/repo.git']]],
            $clone('pull-interrupted'),
            $clone('pull-lost'),
            [
                ['git', 'extra', ['clone', '-q', '--no-hardlinks', '{root}/extra/remote.git', 'pusher']],
                ['file', 'extra/pusher/pushed.txt', "Pushed after the clones.\n"],
                ['git', 'extra/pusher', ['add', '-A']],
                ['git', 'extra/pusher', ['commit', '-q', '-m', 'Pushed after the clones']],
                ['git', 'extra/pusher', ['push', '-q', 'origin', 'HEAD:refs/heads/main']],
            ],
            $git('description-due'),
            [
                ['dir', 'projects/note-due'],
                ['file', 'projects/note-due/README.md', "# note-due\n\nPlain notes.\n"],
                ['file', 'projects/note-due/notes/first.md', "A first note.\n"],
            ],
        );
    }

    /**
     * What the package's paths left on disk that the recipe's own steps do
     * not make: the due and interrupted pulls fetched the pushed commit
     * (the due one also fast-forwarded to it), and the interrupted update
     * left git's index lock.
     *
     * @return list<list<mixed>>
     */
    protected static function savedStateAfterPaths(): array
    {
        return [
            ['git', 'projects/pull-due', ['fetch', '-q', 'origin']],
            ['git', 'projects/pull-due', ['merge', '-q', '--ff-only', 'origin/main']],
            ['git', 'projects/pull-interrupted', ['fetch', '-q', 'origin']],
            ['file', 'projects/pull-interrupted/.git/index.lock', ''],
        ];
    }

    /** POST settings/analysis-model/test as $user (202); returns the test's id. */
    private function requestSavedStateModelTest(User $user, string $serverId, string $model): string
    {
        $response = $this->actingAs($user)->postJson($this->api('/settings/analysis-model/test'), [
            'server_id' => $serverId,
            'model'     => $model,
        ]);
        $response->assertStatus(202);

        return (string) $response->json('id');
    }
}
