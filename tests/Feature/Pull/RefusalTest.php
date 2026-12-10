<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * Every repository state a pull must refuse, driven through the sweep and
 * the queue: each records its code and its documented sentence, leaves the
 * repository unchanged byte for byte (or changed only by the fetch, for the
 * refusals decided after one), leaves `ORIG_HEAD` alone (no merge was
 * run), and sets no back-off.
 */
class RefusalTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private PullRepoBuilder $repos;

    /** @var list<string> directories outside the run root to remove at the end */
    private array $outside = [];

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
        foreach ($this->outside as $dir) {
            (new Process(['rm', '-rf', $dir]))->run();
        }
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        parent::tearDown();
    }

    /**
     * case => [PullRepoBuilder refusal case, code, values for the sentence,
     * 'none' (no fetch may succeed) or 'fetch' (decided after the fetch)].
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function repositoryRefusals(): array
    {
        return [
            'overlapping unstaged change'    => ['unstaged_overlap', 'uncommitted_in_way', ['names' => 'README.md'], 'fetch'],
            'overlapping staged change only' => ['staged_overlap', 'uncommitted_in_way', ['names' => 'README.md'], 'fetch'],
            'untracked file in the way'      => ['untracked_in_way', 'local_file_in_way', ['names' => 'new.txt'], 'fetch'],
            'ignored file in the way'        => ['ignored_in_way', 'local_file_in_way', ['names' => 'debug.log'], 'fetch'],
            'no upstream'                    => ['no_upstream', 'no_upstream', [], 'none'],
            'no remote'                      => ['no_remote', 'no_remote', [], 'none'],
            'upstream a local branch'        => ['upstream_local', 'no_remote', [], 'none'],
            'detached'                       => ['detached', 'detached', [], 'none'],
            'unborn'                         => ['unborn_with_upstream', 'unborn', [], 'none'],
            'merge in progress'              => ['merge_in_progress', 'operation_in_progress', ['op' => 'merge'], 'none'],
            'rebase (merge backend)'         => ['rebase_merge', 'operation_in_progress', ['op' => 'rebase'], 'none'],
            'rebase (apply backend)'         => ['rebase_apply', 'operation_in_progress', ['op' => 'rebase'], 'none'],
            'cherry-pick in progress'        => ['cherry_pick', 'operation_in_progress', ['op' => 'cherry-pick'], 'none'],
            'revert in progress'             => ['revert', 'operation_in_progress', ['op' => 'revert'], 'none'],
            'bisect in progress'             => ['bisect', 'operation_in_progress', ['op' => 'bisect'], 'none'],
            'index.lock held'                => ['index_lock', 'busy', [], 'none'],
            'upstream deleted'               => ['upstream_deleted', 'upstream_gone', [], 'fetch'],
            'force-pushed upstream'          => ['force_pushed', 'diverged', ['n' => 1, 'm' => 1], 'fetch'],
            'shallow beyond reach'           => ['shallow', 'shallow', [], 'fetch'],
            'shallow roots not updatable'    => ['shallow_update', 'shallow', [], 'fetch'],
            'partial clone'                  => ['partial_clone', 'unsafe_config', [], 'none'],
            'filter in the current attributes' => ['filtered_current', 'filtered_files', [], 'fetch'],
            'filter in the new commit'       => ['filtered_new', 'filtered_files', [], 'fetch'],
        ];
    }

    #[Test]
    #[DataProvider('repositoryRefusals')]
    public function each_refusal_records_its_sentence_and_changes_nothing(string $case, string $code, array $values, string $unchanged): void
    {
        $r = $this->repos->refusal($case);
        $dir = $r['dir'];
        $id = $this->addPullRepo($this->repos, $dir);
        $this->assertSame('git', $this->projectRow($id)['kind'], 'premise: the first check found a git repository');

        $origHead = @file_get_contents($dir.'/.git/ORIG_HEAD');
        $marker = $this->repos->markerLogs($dir)[0];
        $before = PullSnapshot::take($dir);

        $at = $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame($code, $pull['pull_result'], "{$case}: the result code");
        $this->assertSame(self::pullSentence($code, $values), $pull['pull_message'], "{$case}: the documented sentence");

        if ($unchanged === 'none') {
            PullSnapshot::assertUnchanged($before, $case);
        } else {
            PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', $r['branch'], $case);
        }
        $this->assertSame($origHead, @file_get_contents($dir.'/.git/ORIG_HEAD'), "{$case}: ORIG_HEAD unchanged (no merge ran)");
        $this->assertSame($r['head'], $this->repos->rev($dir, 'HEAD'), "{$case}: HEAD unchanged");
        $this->assertFileDoesNotExist($marker, "{$case}: no filter or other program of the repository ran");

        $this->assertSame(0, (int) $pull['pull_failures'], "{$case}: no back-off");
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString(), "{$case}: tried again an interval later");
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertNull($pull['pull_attempt_id'], 'the lease is released');

        if ($case === 'ignored_in_way') {
            $this->assertSame("mine, ignored\n", file_get_contents($dir.'/debug.log'), 'the ignored file is never overwritten');
        }
        if ($case === 'untracked_in_way') {
            $this->assertSame("mine, untracked\n", file_get_contents($dir.'/new.txt'));
        }
    }

    #[Test]
    public function a_file_where_the_update_needs_a_directory_is_in_the_way(): void
    {
        $r = $this->repos->refusal('file_where_directory');
        $dir = $r['dir'];
        $id = $this->addPullRepo($this->repos, $dir);
        $before = PullSnapshot::take($dir);

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('local_file_in_way', $pull['pull_result']);
        // Either name is accepted: the blocking file (`dir`) or the path
        // the update creates (`dir/file.txt`).
        $this->assertContains($pull['pull_message'], [
            self::pullSentence('local_file_in_way', ['names' => 'dir']),
            self::pullSentence('local_file_in_way', ['names' => 'dir/file.txt']),
        ]);
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertSame("mine, a file where a directory is needed\n", file_get_contents($dir.'/dir'));
    }

    #[Test]
    public function a_diverged_branch_names_both_counts_and_stores_them(): void
    {
        $r = $this->repos->refusal('diverged');
        $dir = $r['dir'];
        // behind 3, ahead 2.
        $this->repos->pushCommits($r['pusher'], 2);
        $this->repos->builder()->commit($dir, 'Second local commit', ['local-2.txt' => "local 2\n"]);
        $id = $this->addPullRepo($this->repos, $dir);
        $head = $this->repos->head($dir);
        $origHead = @file_get_contents($dir.'/.git/ORIG_HEAD');
        $before = PullSnapshot::take($dir);

        $at = $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('diverged', $pull['pull_result']);
        $this->assertSame(self::pullSentence('diverged', ['n' => 3, 'm' => 2]), $pull['pull_message']);
        $this->assertSame(3, (int) $pull['pull_behind']);
        $this->assertSame(2, (int) $pull['pull_ahead']);
        $this->assertSame($at->toDateTimeString(), Carbon::parse($pull['pull_fetched_at'])->toDateTimeString(), 'the fetch is recorded');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
        $this->assertSame($head, $this->repos->head($dir));
        $this->assertSame($origHead, @file_get_contents($dir.'/.git/ORIG_HEAD'));
        $this->assertSame(0, (int) $pull['pull_failures'], 'no back-off');
    }

    #[Test]
    public function the_names_in_the_way_are_at_most_five_and_secret_names_are_only_counted(): void
    {
        $remote = $this->repos->bareRemote();
        $files = [];
        foreach (['f1.txt', 'f2.txt', 'f3.txt', 'f4.txt', 'f5.txt', 'f6.txt', '.env', 'id_rsa'] as $name) {
            $files[$name] = "first {$name}\n";
        }
        $seed = $this->repos->pusher($remote, 'seed');
        $this->repos->builder()->commit($seed, 'Eight files', $files);
        $this->assertSame(0, $this->repos->plainGit($seed, ['push', '-q', 'origin', 'HEAD:refs/heads/main'])->getExitCode());
        $dir = $this->repos->clone($remote);
        $pusher = $this->repos->pusher($remote);
        $this->repos->pushCommits($pusher, 1, array_map(static fn (string $c): string => 'pushed '.$c, $files));
        $id = $this->addPullRepo($this->repos, $dir);
        foreach (array_keys($files) as $name) {
            file_put_contents($dir.'/'.$name, "mine {$name}\n");
        }
        $before = PullSnapshot::take($dir);

        $this->firstPull();

        $pull = $this->pullColumns($id);
        $this->assertSame('uncommitted_in_way', $pull['pull_result']);
        $message = (string) $pull['pull_message'];
        $prefix = 'Not pulled: uncommitted changes to files the update would change are in the way: ';
        $this->assertStringStartsWith($prefix, $message);
        $this->assertStringEndsWith(' and 3 more.', $message, 'one more plain name and the two secret names are counted');
        $this->assertStringNotContainsString('.env', $message, 'a possibly secret name is never shown');
        $this->assertStringNotContainsString('id_rsa', $message);
        $shown = explode(', ', substr($message, strlen($prefix), -strlen(' and 3 more.')));
        $this->assertCount(5, $shown, 'five names are shown');
        $this->assertSame([], array_diff($shown, ['f1.txt', 'f2.txt', 'f3.txt', 'f4.txt', 'f5.txt', 'f6.txt']), 'only the plain names are shown');
        PullSnapshot::assertUnchangedBeyondFetch($before, 'origin', 'main');
    }

    // ------------------------------------------------------------------
    // The path gate (shared with the scan), each with the scan's sentence.
    // ------------------------------------------------------------------

    #[Test]
    public function a_path_outside_the_allowed_roots_now_is_not_pulled(): void
    {
        [$dir, $id] = $this->addedCloneWithPushedCommit();
        $elsewhere = $this->repos->root().'/elsewhere';
        mkdir($elsewhere);
        $this->allowRoots($elsewhere);
        $before = PullSnapshot::take($dir);

        $this->firstPull();

        $this->assertPathRefusal($id, 'outside_allowed');
        PullSnapshot::assertUnchanged($before);
    }

    #[Test]
    public function a_directory_replaced_by_a_link_is_not_pulled(): void
    {
        [$dir, $id] = $this->addedCloneWithPushedCommit();
        rename($dir, $dir.'-copy');
        symlink($dir.'-copy', $dir);
        $before = PullSnapshot::take($dir.'-copy');

        $this->firstPull();

        $this->assertPathRefusal($id, 'relocated');
        PullSnapshot::assertUnchanged($before);
        $this->assertTrue(is_link($dir), 'the link is left as it was');
    }

    #[Test]
    public function an_unreadable_directory_is_not_pulled(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: mode 000 does not stop root from reading');
        }
        [$dir, $id] = $this->addedCloneWithPushedCommit();
        $mode = fileperms($dir) & 07777;
        $before = PullSnapshot::take($dir);
        chmod($dir, 0);
        try {
            $this->firstPull();
        } finally {
            chmod($dir, $mode);
        }

        $this->assertPathRefusal($id, 'unreadable');
        PullSnapshot::assertUnchanged($before);
    }

    #[Test]
    public function a_directory_removed_since_the_last_check_is_not_pulled(): void
    {
        [$dir, $id] = $this->addedCloneWithPushedCommit();
        (new Process(['rm', '-rf', $dir]))->mustRun();
        $this->assertFalse((bool) $this->projectRow($id)['missing'], 'premise: the project is not marked missing yet');

        $this->firstPull();

        $this->assertPathRefusal($id, 'directory_missing');
        $this->assertFileDoesNotExist($dir, 'nothing is created');
    }

    #[Test]
    public function repository_data_outside_the_allowed_roots_is_not_pulled(): void
    {
        [$dir, $id] = $this->addedCloneWithPushedCommit();
        $outside = sys_get_temp_dir().'/pp-outside-'.bin2hex(random_bytes(6));
        $this->outside[] = $outside;
        mkdir($outside);
        rename($dir.'/.git', $outside.'/repo.git');
        file_put_contents($dir.'/.git', 'gitdir: '.$outside."/repo.git\n");
        $this->assertSame(0, $this->repos->plainGit($dir, ['rev-parse', '--git-dir'])->getExitCode(), 'premise: git finds the repository through the link file');
        $before = PullSnapshot::take($dir);
        $beforeData = PullSnapshot::take($outside);

        $this->firstPull();

        $this->assertPathRefusal($id, 'git_outside_allowed');
        PullSnapshot::assertUnchanged($before);
        PullSnapshot::assertUnchanged($beforeData, 'the repository data outside the roots');
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string} a clone with one pushed commit waiting, added and checked */
    private function addedCloneWithPushedCommit(): array
    {
        $remote = $this->repos->bareRemote();
        $dir = $this->repos->clone($remote);
        $this->repos->pushCommits($this->repos->pusher($remote));

        return [$dir, $this->addPullRepo($this->repos, $dir)];
    }

    private function assertPathRefusal(string $id, string $code): void
    {
        $pull = $this->pullColumns($id);
        $this->assertSame($code, $pull['pull_result']);
        $this->assertSame(self::pullSentence($code), $pull['pull_message'], 'the scan\'s sentence after "Not pulled: "');
        $this->assertSame(0, (int) $pull['pull_failures'], 'no back-off');
        $this->assertNull($pull['pull_fetched_at'], 'nothing was fetched');
    }
}
