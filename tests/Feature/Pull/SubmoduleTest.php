<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A superproject whose submodule's remote also gained commits, with the
 * repository asking for recursion (`submodule.recurse`,
 * `fetch.recurseSubmodules`), and an update that moves the submodule's
 * pointer: the superproject is fast-forwarded, the submodule's working
 * directory and its repository data are left byte for byte, and no git
 * process runs in the submodule.
 */
class SubmoduleTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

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
    public function the_superproject_is_fast_forwarded_and_the_submodule_is_left_alone(): void
    {
        // Control: plain git on an identical copy recurses into the submodule.
        $control = $this->repos->hostileControl('submodule.recurse');
        $this->assertTrue($control['live'], 'premise: plain git fetches the submodule ("Fetching submodule")');

        $case = $this->repos->hostileCase('submodule.recurse');
        $dir = $case['dir'];
        $this->assertNotSame(
            $this->gitlinkIn($case['pusher'], $case['head']),
            $this->gitlinkIn($case['pusher'], $case['new']),
            'premise: the update moves the submodule\'s pointer'
        );
        $id = $this->addPullRepo($this->repos, $dir);
        $sub = PullSnapshot::take($dir.'/sub');
        $modules = PullSnapshot::take($dir.'/.git/modules');
        $subHead = $this->repos->rev($dir.'/sub', 'HEAD');

        $this->repos->gitLogging($dir);
        @unlink($this->repos->gitLoggingLog($dir));
        $this->repos->gitLogging($dir.'/sub');
        @unlink($this->repos->gitLoggingLog($dir.'/sub'));

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('pulled', $pull['pull_result']);
        $this->assertSame($case['new'], $this->repos->head($dir), 'the superproject is fast-forwarded');
        PullSnapshot::assertUnchanged($sub, 'the submodule\'s working directory');
        PullSnapshot::assertUnchanged($modules, 'the submodule\'s repository data (.git/modules)');
        $this->assertSame($subHead, $this->repos->rev($dir.'/sub', 'HEAD'), 'the submodule\'s head did not move');

        $this->assertSame([], $this->gitLog($dir.'/sub', allowEmpty: true), 'no git process was started in the submodule');
        foreach ($this->gitLog($dir) as $entry) {
            $this->assertStringNotContainsString('.git/modules', $entry['args'], 'no git process names the submodule\'s repository');
        }
        $this->assertSame(1, count(array_filter($this->gitSubcommands($dir), static fn (string $s): bool => $s === 'fetch')), 'one fetch, of the superproject');
    }

    /** The submodule pointer recorded in commit $oid, read in $dir. */
    private function gitlinkIn(string $dir, string $oid): string
    {
        $process = $this->repos->plainGit($dir, ['rev-parse', $oid.':sub']);
        $this->assertSame(0, $process->getExitCode(), 'premise: commit '.$oid.' records a submodule pointer');

        return trim($process->getOutput());
    }
}
