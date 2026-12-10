<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * A repository whose own settings name a program, a transport or a
 * credential source, pulled through the sweep and the queue. For every
 * vector the control comes first: plain git on an identical copy shows the
 * vector live (a marker ran, a stand-in saw a request or a header, git's
 * trace shows a child), so the pull's silence is proof and not an accident
 * of the fixture. Then the pull:
 *
 * - vectors an override neutralises are pulled (or fail at the remote they
 *   need, with that remote's sentence) and nothing the repository names runs;
 * - vectors that cannot be neutralised are refused before anything reaches
 *   the network (`unsafe_config`, `unsupported_remote`) or before the update
 *   (`filtered_files`), the directory unchanged, no request at a bundle or
 *   proxy stand-in and no account credential sent anywhere.
 *
 * Vectors plain git 2.53 does not honour (the control finds them not live)
 * stay in the fixture as a defence and are not counted as proof:
 * `hook.pre-merge-commit`, `hook.post-checkout`, `core.pager`,
 * `merge.driver`, `hook.config`. Vectors nothing here can observe
 * (`fetch.bundleURI.file`, `http.url.sslVerify`, `credential.username`)
 * are refused all the same.
 */
class PullHostileRepositoryTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        config(['project-portfolio.ssh_binary' => $this->sshWrapper()]);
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

    /**
     * vector => [what plain git does with it (true live, false not live,
     * null not observable here), the pull's result code, how the directory
     * is left: 'pulled', 'none' (no fetch may succeed) or 'fetch' (decided
     * after the fetch)].
     *
     * @return array<string, array{0: ?bool, 1: string, 2: string}>
     */
    public static function vectors(): array
    {
        return [
            // Neutralised by an override: the pull goes on and nothing runs.
            'hook.reference-transaction' => [true, 'pulled', 'pulled'],
            'hook.post-merge'            => [true, 'pulled', 'pulled'],
            'hook.post-index-change'     => [true, 'pulled', 'pulled'],
            'core.hooksPath'             => [true, 'pulled', 'pulled'],
            'core.fsmonitor'             => [true, 'pulled', 'pulled'],
            'remote.uploadpack'          => [true, 'pulled', 'pulled'],
            'core.alternateRefsCommand'  => [true, 'pulled', 'pulled'],
            'merge.autoStash'            => [true, 'pulled', 'pulled'],
            'merge.verifySignatures'     => [true, 'pulled', 'pulled'],
            'diff.external'              => [true, 'pulled', 'pulled'],
            'diff.textconv'              => [true, 'pulled', 'pulled'],
            'diff.command'               => [true, 'pulled', 'pulled'],
            'submodule.recurse'          => [true, 'pulled', 'pulled'],
            'gc.auto'                    => [true, 'pulled', 'pulled'],
            'replace.ref'                => [true, 'pulled', 'pulled'],
            // Neutralised, at a remote the vector needs that cannot serve a
            // pull (a closed ssh or git:// port, an http remote answering 401):
            // the remote's own sentence, and still nothing of the repository runs.
            'core.sshCommand'            => [true, 'unreachable', 'none'],
            'core.gitProxy'              => [true, 'unreachable', 'none'],
            'credential.helper'          => [true, 'credentials_missing', 'none'],
            'credential.url.helper'      => [true, 'credentials_missing', 'none'],
            'credential.include'         => [true, 'credentials_missing', 'none'],
            'core.askPass'               => [true, 'credentials_missing', 'none'],
            // Refused before the fetch.
            'url.insteadOf'              => [true, 'unsupported_remote', 'none'],
            'remote.vcs'                 => [true, 'unsafe_config', 'none'],
            'fetch.bundleURI'            => [true, 'unsafe_config', 'none'],
            'fetch.bundleURI.file'       => [null, 'unsafe_config', 'none'],
            'http.proxy'                 => [true, 'unsafe_config', 'none'],
            'remote.proxy'               => [true, 'unsafe_config', 'none'],
            'http.extraHeader'           => [true, 'unsafe_config', 'none'],
            'http.cookieFile'            => [true, 'unsafe_config', 'none'],
            'http.url.sslVerify'         => [null, 'unsafe_config', 'none'],
            'credential.username'        => [null, 'unsafe_config', 'none'],
            // Refused after the fetch, before the update.
            'filter.new-commit'          => [true, 'filtered_files', 'fetch'],
            // Not live in 2.53: kept as a defence, never counted as proof.
            'hook.pre-merge-commit'      => [false, 'pulled', 'pulled'],
            'hook.post-checkout'         => [false, 'pulled', 'pulled'],
            'core.pager'                 => [false, 'pulled', 'pulled'],
            'merge.driver'               => [false, 'pulled', 'pulled'],
            'hook.config'                => [false, 'unsafe_config', 'none'],
        ];
    }

    #[Test]
    public function every_vector_of_the_fixture_is_covered(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(PullRepoBuilder::VECTORS), array_keys(self::vectors()));
    }

    #[Test]
    #[DataProvider('vectors')]
    public function nothing_the_repository_names_runs_during_a_pull(?bool $live, string $code, string $left): void
    {
        $vector = $this->dataName();

        // The control: plain git on an identical copy.
        $control = $this->repos->hostileControl($vector);
        $this->assertSame($live, $control['live'], "premise: {$vector} under plain git\n".$control['output']);

        // The pull.
        $case = $this->repos->hostileCase($vector);
        $dir = $case['dir'];
        if ($case['home'] !== null) {
            // An account helper that answers, so a credential could travel.
            config(['project-portfolio.pull_home' => $case['home']]);
        }
        if ($vector === 'replace.ref') {
            $this->replaceTheUpdate($case);
        }
        $id = $this->addPullRepo($this->repos, $dir);
        $this->assertSame('git', $this->projectRow($id)['kind'], 'premise: the first check found a git repository');
        if ($vector === 'gc.auto') {
            $this->repos->trace2($dir);
        }
        $this->repos->markerLogs($dir);
        $markersBefore = PullRepoBuilder::markerFiles();
        $before = PullSnapshot::take($dir);
        $subHead = $vector === 'submodule.recurse' ? $this->repos->rev($dir.'/sub', 'HEAD') : null;

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame($code, $pull['pull_result'], "{$vector}: the result code");
        $values = $code === 'pulled' ? ['n' => $this->realCount($case)] : [];
        $this->assertSame(self::pullSentence($code, $values), $pull['pull_message'], "{$vector}: the documented sentence");
        $this->assertSame([], PullRepoBuilder::newMarkers($markersBefore), "{$vector}: no program the repository names ran");

        match ($left) {
            'pulled' => $this->assertSame($case['new'], $this->repos->head($dir), "{$vector}: HEAD is the remote's real commit"),
            'none'   => PullSnapshot::assertUnchanged($before, $vector),
            'fetch'  => PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main', $vector),
        };
        if ($code === 'pulled') {
            $this->assertSame($this->realCount($case), (int) $pull['pull_commits'], "{$vector}: the commits counted in the real history");
        }

        // No stand-in but the remote ever saw a request, and the remote saw
        // none when the pull was refused before the network. Where the
        // remote was asked, no credential travelled (the account has none
        // here; the repository's helpers and askpass are not asked).
        foreach ($case['standIns'] as $role => $standIn) {
            if ($role !== 'remote' || in_array($code, ['unsafe_config', 'unsupported_remote'], true)) {
                $this->assertSame([], $standIn->requests(), "{$vector}: the {$role} stand-in received no request");
            } else {
                $this->assertFalse($standIn->sawHeader('Authorization'), "{$vector}: no credential reached the remote");
            }
        }

        $this->afterThePull($vector, $case, $subHead);
    }

    /**
     * Addresses that name a transport program directly: refused as an
     * unsupported address before anything runs. The control shows the
     * `ext::` command and a `<helper>::` remote helper run under plain git.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function programAddresses(): array
    {
        return [
            'ext::'      => ['ext', true],
            '<helper>::' => ['helper', true],
            'fd::'       => ['fd', false],
        ];
    }

    #[Test]
    #[DataProvider('programAddresses')]
    public function an_address_that_names_a_program_is_unsupported(string $form, bool $controlled): void
    {
        $marker = $this->repos->bin('marker');
        $helperDir = $this->repos->root().'/helper-bin';
        if (!is_dir($helperDir)) {
            mkdir($helperDir, 0700, true);
            file_put_contents($helperDir.'/git-remote-ppevil', "#!/bin/sh\nexec ".escapeshellarg($marker)." remote-helper \"\$@\"\n");
            chmod($helperDir.'/git-remote-ppevil', 0700);
        }
        $address = match ($form) {
            'ext'    => 'ext::'.$marker.' %S repo',
            'helper' => 'ppevil::somewhere',
            'fd'     => 'fd::3',
        };

        $remote = $this->repos->bareRemote('addr-remote');
        $pusher = $this->repos->pusher($remote, 'addr-pusher');

        if ($controlled) {
            $copy = $this->repos->clone($remote, 'addr-control');
            $this->repos->remoteAddress($copy, $address);
            $log = $this->repos->root().'/addr-control-markers.log';
            $env = ['PP_MARKER' => $log, 'PATH' => $helperDir.':'.(string) getenv('PATH')];
            $this->repos->plainGit($copy, ['-c', 'protocol.ext.allow=always', 'fetch', 'origin'], $env);
            $this->assertFileExists($log, "premise: plain git runs the program the {$form} address names");
        }

        $dir = $this->repos->clone($remote, 'addr-clone');
        $this->repos->pushCommits($pusher);
        $this->repos->remoteAddress($dir, $address);
        $id = $this->addPullRepo($this->repos, $dir);
        $this->repos->markerLogs($dir);
        $markersBefore = PullRepoBuilder::markerFiles();
        $before = PullSnapshot::take($dir);

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('unsupported_remote', $pull['pull_result']);
        $this->assertSame(
            'Not pulled: the remote\'s address type is not supported. Clarion pulls over https, http, ssh, git, or from a path inside the allowed locations.',
            $pull['pull_message'],
        );
        PullSnapshot::assertUnchanged($before, $form);
        $this->assertSame([], PullRepoBuilder::newMarkers($markersBefore), 'nothing the address names ran');
    }

    /**
     * The partial-clone keys on an ordinary clone (the real partial clone is
     * RefusalTest's case): refused before the fetch, so no lazy fetch can
     * follow the update.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function partialCloneKeys(): array
    {
        return [
            'remote.origin.promisor'  => ['remote.origin.promisor', 'true'],
            'extensions.partialClone' => ['extensions.partialClone', 'origin'],
        ];
    }

    #[Test]
    #[DataProvider('partialCloneKeys')]
    public function a_partial_clone_setting_is_unsafe(string $key, string $value): void
    {
        $remote = $this->repos->bareRemote('partial-remote');
        $pusher = $this->repos->pusher($remote, 'partial-pusher');
        $dir = $this->repos->clone($remote, 'partial-clone');
        $this->repos->pushCommits($pusher);
        $this->assertSame(0, $this->repos->plainGit($dir, ['config', $key, $value])->getExitCode());
        $id = $this->addPullRepo($this->repos, $dir);
        $before = PullSnapshot::take($dir);

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('unsafe_config', $pull['pull_result']);
        $this->assertSame(self::pullSentence('unsafe_config'), $pull['pull_message']);
        PullSnapshot::assertUnchanged($before, $key);
    }

    // ------------------------------------------------------------------

    /** Checks that apply to one vector only. */
    private function afterThePull(string $vector, array $case, ?string $subHead): void
    {
        $dir = $case['dir'];
        switch ($vector) {
            case 'gc.auto':
                $this->assertTrue($this->repos->trace2Seen($dir), 'premise: git traced the pull\'s processes');
                $this->assertSame([], PullRepoBuilder::housekeeping($this->repos->trace2Children($dir)), 'no gc, maintenance, repack, prune or commit-graph process ran');
                break;

            case 'merge.autoStash':
                $this->assertNull($this->repos->rev($dir, 'refs/stash'), 'nothing was stashed');
                $status = $this->repos->plainGit($dir, ['status', '--porcelain'])->getOutput();
                $this->assertStringContainsString("A  local-only.txt\n", $status, 'the user\'s staged file is still staged');
                break;

            case 'submodule.recurse':
                $this->assertSame($subHead, $this->repos->rev($dir.'/sub', 'HEAD'), 'the submodule was not updated');
                break;

            case 'replace.ref':
                $honoured = $this->repos->plainGit($dir, ['merge-base', '--is-ancestor', $case['head'], $case['new']]);
                $this->assertSame(1, $honoured->getExitCode(), 'premise: with the repository\'s replacements honoured the update looks unrelated');
                break;
        }
    }

    /**
     * Add the repository's own replacement for the waiting update too: a
     * commit with no parent stands in for it, so a pull that honoured
     * replacements would see an unrelated history instead of a
     * fast-forward.
     */
    private function replaceTheUpdate(array $case): void
    {
        $dir = $case['dir'];
        $tree = trim($this->repos->plainGit($dir, ['rev-parse', $case['head'].'^{tree}'])->getOutput());
        $process = $this->repos->plainGit($dir, ['commit-tree', $tree, '-m', 'Replacement of the update']);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $stand = trim($process->getOutput());
        $this->assertSame(0, $this->repos->plainGit($dir, ['update-ref', 'refs/replace/'.$case['new'], $stand])->getExitCode());
    }

    /** The commits between the old head and the update, in the real history (replacements ignored). */
    private function realCount(array $case): int
    {
        $process = $this->repos->plainGit($case['pusher'], ['--no-replace-objects', 'rev-list', '--count', $case['head'].'..'.$case['new']]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return (int) trim($process->getOutput());
    }

    /**
     * An ssh program for the pull that reads only the test's own client
     * configuration (an empty known-hosts file, no key, no agent), so a
     * pull never touches the developer's ssh setup.
     */
    private function sshWrapper(): string
    {
        $dir = $this->repos->root().'/ssh-client';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/known_hosts', '');
        file_put_contents($dir.'/ssh_config', implode("\n", [
            'Host *',
            '  UserKnownHostsFile '.$dir.'/known_hosts',
            '  GlobalKnownHostsFile /dev/null',
            '  IdentityFile '.$dir.'/no-key',
            '  IdentitiesOnly yes',
            '  IdentityAgent none',
            '',
        ]));
        $ssh = trim((string) shell_exec('command -v ssh'));
        $this->assertNotSame('', $ssh, 'ssh is required by the pull tests');
        file_put_contents($dir.'/ssh', "#!/bin/sh\nexec ".escapeshellarg($ssh).' -F '.escapeshellarg($dir.'/ssh_config')." \"\$@\"\n");
        chmod($dir.'/ssh', 0700);

        return $dir.'/ssh';
    }
}
