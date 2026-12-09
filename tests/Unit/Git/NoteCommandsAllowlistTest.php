<?php

namespace Tests\Unit\Git;

use ClarionApp\ProjectPortfolio\Git\GitCommand;
use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Support\GitRepoBuilder;
use Tests\TestCase;

/**
 * The six git shapes the change notes read history with.
 *
 * Each takes only object ids (40 or 64 lowercase hex digits); anything else
 * (an option, a ref name, a range, a path, an uppercase or wrong-length id)
 * is refused with `git_unsafe_command` before a process starts. Through the
 * logging wrapper, each starts git with the hardened prefix, the verified
 * git dir and exactly its arguments. For the three probes (`commitExists`,
 * `isAncestor`, `mergeBase`) exit 1 is an answer; any other non-zero exit
 * is `git_failed`. Ranges are pinned to the head oid given, never to the
 * symbolic HEAD. The empty tree id comes from the object format.
 */
class NoteCommandsAllowlistTest extends TestCase
{
    private GitRepoBuilder $builder;

    /** The wrapper log paths this test reads, removed in tearDown. */
    private array $logPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GitRepoBuilder();
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        $this->builder->cleanup();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // The arguments each shape starts git with.
    // ------------------------------------------------------------------

    #[Test]
    public function each_shape_starts_git_with_the_verified_git_dir_and_exactly_its_arguments(): void
    {
        [$path, $c1, $c2, $c3] = $this->linearRepo();
        $this->pointGitAtTheLoggingWrapper($path);
        $repo = $this->verifiedRepo($path);

        $calls = [
            'commitExists' => [
                static fn (GitRunner $r) => $r->commitExists($path, $repo, $c2),
                "rev-parse --verify --quiet {$c2}^{commit}",
            ],
            'isAncestor' => [
                static fn (GitRunner $r) => $r->isAncestor($path, $repo, $c1, $c3),
                "merge-base --is-ancestor {$c1} {$c3}",
            ],
            'mergeBase' => [
                static fn (GitRunner $r) => $r->mergeBase($path, $repo, $c1, $c3),
                "merge-base {$c1} {$c3}",
            ],
            'rangeSubjects with a start' => [
                static fn (GitRunner $r) => $r->rangeSubjects($path, $repo, $c1, $c3),
                "log -n 200 --no-show-signature --format=%s%x00 {$c1}..{$c3}",
            ],
            'rangeSubjects of all' => [
                static fn (GitRunner $r) => $r->rangeSubjects($path, $repo, null, $c3),
                "log -n 200 --no-show-signature --format=%s%x00 {$c3}",
            ],
            'rangeCount with a start' => [
                static fn (GitRunner $r) => $r->rangeCount($path, $repo, $c1, $c3),
                "rev-list --count {$c1}..{$c3}",
            ],
            'rangeCount of all' => [
                static fn (GitRunner $r) => $r->rangeCount($path, $repo, null, $c3),
                "rev-list --count {$c3}",
            ],
            'diffNumstat' => [
                static fn (GitRunner $r) => $r->diffNumstat($path, $repo, $c1, $c3),
                "diff --numstat -z --no-renames --no-ext-diff --no-textconv --no-color --ignore-submodules=all {$c1} {$c3}",
            ],
        ];

        foreach ($calls as $name => [$call, $expected]) {
            @unlink($this->logPathFor($path));
            $call(new GitRunner());

            $entries = $this->verifiedEntries($path);
            $this->assertCount(1, $entries, "{$name}: one git process with the verified git dir is started");
            $this->assertSame($this->prefix($path, $path.'/.git').$expected, $entries[0]['args'], "{$name}: exactly its arguments");
            $this->assertSame('/dev/null', $entries[0]['env']['GIT_CONFIG_GLOBAL'] ?? null, "{$name}: the replaced environment");
            $this->assertSame(dirname($path), $entries[0]['env']['GIT_CEILING_DIRECTORIES'] ?? null, "{$name}: the ceiling is the parent of the project");
        }
    }

    #[Test]
    public function sixty_four_digit_object_ids_are_accepted(): void
    {
        $path = $this->builder->sha256();
        $first = $this->builder->head($path);
        $second = $this->builder->commit($path, 'second', ['README.md' => "hello\nagain\n"]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $second, 'premise: a SHA-256 repository');
        $this->pointGitAtTheLoggingWrapper($path);
        $repo = $this->verifiedRepo($path);
        $runner = new GitRunner();

        $this->assertTrue($runner->commitExists($path, $repo, $second));
        $this->assertTrue($runner->isAncestor($path, $repo, $first, $second));
        $this->assertSame($first, $runner->mergeBase($path, $repo, $first, $second));
        $this->assertSame(['second'], $runner->rangeSubjects($path, $repo, $first, $second));
        $this->assertSame(2, $runner->rangeCount($path, $repo, null, $second));
        $this->assertSame(1, $runner->diffNumstat($path, $repo, $first, $second)['total_files']);

        $args = array_column($this->verifiedEntries($path), 'args');
        $this->assertContains($this->prefix($path, $path.'/.git')."rev-list --count {$second}", $args);
    }

    // ------------------------------------------------------------------
    // Refusals.
    // ------------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function notObjectIds(): array
    {
        return [
            'an option'              => ['-x'],
            'an option-like id'      => ['--output=/tmp/x'],
            'the symbolic HEAD'      => ['HEAD'],
            'a range'                => ['a..b'],
            'a range of ids'         => [str_repeat('a', 40).'..'.str_repeat('b', 40)],
            'a branch name'          => ['main'],
            'a path'                 => ['src/file.txt'],
            'an uppercase id'        => [str_repeat('A', 40)],
            'a 39-digit id'          => [str_repeat('a', 39)],
            'a 41-digit id'          => [str_repeat('a', 41)],
            'a 63-digit id'          => [str_repeat('a', 63)],
            'an id with a newline'   => [str_repeat('a', 40)."\n"],
            'an id with a peel'      => [str_repeat('a', 40).'^{tree}'],
            'empty'                  => [''],
        ];
    }

    #[DataProvider('notObjectIds')]
    #[Test]
    public function each_shape_refuses_anything_but_an_object_id(string $bad): void
    {
        $good = str_repeat('a', 40);
        $factories = [
            'commitExists'               => static fn () => GitCommand::commitExists($bad),
            'isAncestor old'             => static fn () => GitCommand::isAncestor($bad, $good),
            'isAncestor head'            => static fn () => GitCommand::isAncestor($good, $bad),
            'mergeBase old'              => static fn () => GitCommand::mergeBase($bad, $good),
            'mergeBase head'             => static fn () => GitCommand::mergeBase($good, $bad),
            'rangeSubjects from'         => static fn () => GitCommand::rangeSubjects($bad, $good),
            'rangeSubjects head'         => static fn () => GitCommand::rangeSubjects($good, $bad),
            'rangeSubjects head of all'  => static fn () => GitCommand::rangeSubjects(null, $bad),
            'rangeCount from'            => static fn () => GitCommand::rangeCount($bad, $good),
            'rangeCount head'            => static fn () => GitCommand::rangeCount($good, $bad),
            'rangeCount head of all'     => static fn () => GitCommand::rangeCount(null, $bad),
            'diffNumstat from'           => static fn () => GitCommand::diffNumstat($bad, $good),
            'diffNumstat to'             => static fn () => GitCommand::diffNumstat($good, $bad),
        ];

        foreach ($factories as $name => $factory) {
            $this->assertSame('git_unsafe_command', $this->failureCodeOf($factory), "{$name} refuses ".json_encode($bad));
        }
    }

    #[Test]
    public function a_refused_call_starts_no_process(): void
    {
        [$path, $c1] = $this->linearRepo();
        $this->pointGitAtTheLoggingWrapper($path);
        $repo = $this->verifiedRepo($path);
        $log = $this->logPathFor($path);
        @unlink($log);

        $calls = [
            'commitExists'  => static fn (GitRunner $r) => $r->commitExists($path, $repo, 'HEAD'),
            'isAncestor'    => static fn (GitRunner $r) => $r->isAncestor($path, $repo, '-x', $c1),
            'mergeBase'     => static fn (GitRunner $r) => $r->mergeBase($path, $repo, $c1, 'main'),
            'rangeSubjects' => static fn (GitRunner $r) => $r->rangeSubjects($path, $repo, 'a..b', $c1),
            'rangeCount'    => static fn (GitRunner $r) => $r->rangeCount($path, $repo, null, strtoupper($c1)),
            'diffNumstat'   => static fn (GitRunner $r) => $r->diffNumstat($path, $repo, $c1, 'README.md'),
        ];

        foreach ($calls as $name => $call) {
            $this->assertSame('git_unsafe_command', $this->failureCodeOf(static fn () => $call(new GitRunner())), "{$name} is refused");
            $this->assertFileDoesNotExist($log, "{$name}: no git process started");
        }
    }

    // ------------------------------------------------------------------
    // What each shape answers, on real repositories.
    // ------------------------------------------------------------------

    #[Test]
    public function commit_exists_answers_whether_the_commit_is_still_there(): void
    {
        $path = $this->builder->repo('rewritten');
        $base = $this->builder->head($path);
        $gone = $this->builder->commit($path, 'will be forgotten', ['a.txt' => "a\n"]);
        $this->builder->resetHard($path, $base);
        $this->builder->forgetCommit($path, $gone);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $this->assertTrue($runner->commitExists($path, $repo, $base), 'the head exists');
        $this->assertFalse($runner->commitExists($path, $repo, $gone), 'a garbage-collected commit does not');
        $this->assertFalse($runner->commitExists($path, $repo, str_repeat('0', 40)), 'an id that never existed does not');
    }

    #[Test]
    public function is_ancestor_and_merge_base_answer_for_related_and_unrelated_history(): void
    {
        [$path, $c1, $c2, $c3] = $this->linearRepo();
        $this->builder->checkout($path, $c1);
        $this->builder->branch($path, 'side');
        $this->builder->checkout($path, 'side');
        $side = $this->builder->commit($path, 'side work', ['side.txt' => "s\n"]);
        $orphan = $this->orphanCommit($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $this->assertTrue($runner->isAncestor($path, $repo, $c1, $c3), 'c1 is an ancestor of c3');
        $this->assertTrue($runner->isAncestor($path, $repo, $c3, $c3), 'a commit is its own ancestor');
        $this->assertFalse($runner->isAncestor($path, $repo, $c3, $c1), 'c3 is not an ancestor of c1');
        $this->assertFalse($runner->isAncestor($path, $repo, $c2, $side), 'main work is not an ancestor of the side branch');

        $this->assertSame($c1, $runner->mergeBase($path, $repo, $c3, $side), 'the fork point');
        $this->assertSame($c2, $runner->mergeBase($path, $repo, $c2, $c3), 'an ancestor is its own merge base');
        $this->assertNull($runner->mergeBase($path, $repo, $c3, $orphan), 'unrelated history has no common commit');
    }

    #[Test]
    public function range_subjects_are_newest_first_cut_and_pinned_to_the_given_head(): void
    {
        [$path, $c1, $c2, $c3] = $this->linearRepo();
        $c4 = $this->builder->commit($path, "Colour \x1b[31mred\x1b[0m and a bell\x07 here", ['b.txt' => "b\n"]);
        $c5 = $this->builder->commit($path, str_repeat("\u{E9}", 300), ['b.txt' => "bb\n"]);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $this->assertSame(['third', 'second'], $runner->rangeSubjects($path, $repo, $c1, $c3), 'c1..c3, newest first');
        $this->assertSame(['second', 'initial'], $runner->rangeSubjects($path, $repo, null, $c2), 'all of c2, not the symbolic HEAD (c5)');
        $this->assertSame([], $runner->rangeSubjects($path, $repo, $c3, $c3), 'an empty range');
        $this->assertSame(
            [str_repeat("\u{E9}", 200), 'Colour [31mred[0m and a bell here'],
            $runner->rangeSubjects($path, $repo, $c3, $c5),
            'control characters removed, each cut to 200 characters'
        );
        $this->assertSame($c5, $this->builder->head($path), 'premise: HEAD is past every range asked for');
        unset($c4);
    }

    #[Test]
    public function range_count_counts_the_range_or_everything(): void
    {
        [$path, $c1, , $c3] = $this->linearRepo();
        $this->builder->commit($path, 'past the range', ['c.txt' => "c\n"]);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $this->assertSame(2, $runner->rangeCount($path, $repo, $c1, $c3));
        $this->assertSame(3, $runner->rangeCount($path, $repo, null, $c3), 'every commit of c3, not of HEAD');
        $this->assertSame(0, $runner->rangeCount($path, $repo, $c3, $c3));
    }

    #[Test]
    public function diff_numstat_reads_lines_binary_files_and_secret_names_between_two_commits(): void
    {
        $path = $this->builder->repo('numstat', 'README.md', "one\ntwo\nthree\n");
        $from = $this->builder->head($path);
        $this->builder->binaryFile($path, 'logo.png');
        $this->builder->writeSecrets($path);
        $to = $this->builder->commit($path, 'many kinds of change', [
            'README.md'  => "one\n2\nthree\nfour\n",
            'src/new.php' => "<?php\n\necho 1;\n",
        ]);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $result = $runner->diffNumstat($path, $repo, $from, $to);

        $this->assertSame([
            ['path' => 'README.md', 'added' => 2, 'removed' => 1, 'binary' => false],
            ['path' => 'src/new.php', 'added' => 3, 'removed' => 0, 'binary' => false],
            ['path' => 'logo.png', 'added' => null, 'removed' => null, 'binary' => true],
        ], $result['entries'], 'three changed lines each (ties by path), then the binary file');
        $this->assertSame(3, $result['secret_count'], 'the .env, id_rsa and server.pem names are counted, not kept');
        $this->assertSame(6, $result['total_files']);
        $this->assertSame(1, $result['binary_count']);
        $this->assertFalse($result['cut_short']);
    }

    #[Test]
    public function diff_numstat_from_the_empty_tree_covers_every_file_of_the_first_commits(): void
    {
        $path = $this->builder->noCommits('first-commits');
        $head = $this->builder->commit($path, 'first', ['a.txt' => "1\n2\n", 'b/c.txt' => "3\n"]);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $result = $runner->diffNumstat($path, $repo, GitRunner::emptyTree(strlen($head)), $head);

        $this->assertSame(['a.txt', 'b/c.txt'], array_column($result['entries'], 'path'));
        $this->assertSame(2, $result['total_files']);
        $this->assertSame(3, $result['total_added']);
    }

    #[Test]
    public function diff_numstat_stops_reading_after_50000_entries(): void
    {
        config(['project-portfolio.git_timeout_seconds' => 120]);
        $path = $this->builder->repo('huge');
        $from = $this->builder->head($path);
        mkdir($path.'/many', 0700);
        for ($i = 0; $i <= 50000; $i++) {
            touch($path.'/many/f'.$i);
        }
        $to = $this->builder->commit($path, '50,001 empty files');
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $result = $runner->diffNumstat($path, $repo, $from, $to);

        $this->assertTrue($result['cut_short'], 'the statistics say they were cut short');
        $this->assertSame(50000, $result['total_files'], 'only 50,000 entries are read');
        $this->assertCount(500, $result['entries']);
    }

    // ------------------------------------------------------------------
    // probe() and exitOneIsAnswer().
    // ------------------------------------------------------------------

    #[Test]
    public function probe_gives_exit_1_as_an_answer_for_the_three_probes(): void
    {
        [$path, $c1, $c2] = $this->linearRepo();
        $orphan = $this->orphanCommit($path);
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);

        $this->assertSame(0, $runner->probe(GitCommand::commitExists($c2), $path, $repo)['exit'], 'an existing commit: exit 0');
        $this->assertSame(1, $runner->probe(GitCommand::commitExists(str_repeat('0', 40)), $path, $repo)['exit'], 'a missing commit: exit 1');
        $this->assertSame(0, $runner->probe(GitCommand::isAncestor($c1, $c2), $path, $repo)['exit']);
        $this->assertSame(1, $runner->probe(GitCommand::isAncestor($c2, $c1), $path, $repo)['exit'], 'not an ancestor: exit 1');

        $base = $runner->probe(GitCommand::mergeBase($c1, $c2), $path, $repo);
        $this->assertSame(0, $base['exit']);
        $this->assertSame($c1, trim($base['output']), 'the merge base is the output');
        $this->assertSame(1, $runner->probe(GitCommand::mergeBase($c2, $orphan), $path, $repo)['exit'], 'no common commit: exit 1');
    }

    #[Test]
    public function probe_gives_git_failed_for_any_other_non_zero_exit(): void
    {
        [$path, $c1] = $this->linearRepo();
        $runner = new GitRunner();
        $repo = $this->verifiedRepo($path);
        $missing = str_repeat('0', 40);

        $this->assertSame('git_failed', $this->failureCodeOf(static fn () => $runner->probe(GitCommand::isAncestor($missing, $c1), $path, $repo)), 'an unknown commit is not an answer');
        $this->assertSame('git_failed', $this->failureCodeOf(static fn () => $runner->probe(GitCommand::mergeBase($c1, $missing), $path, $repo)));
        $this->assertSame('git_failed', $this->failureCodeOf(static fn () => $runner->isAncestor($path, $repo, $missing, $c1)), 'through isAncestor too');
        $this->assertSame('git_failed', $this->failureCodeOf(static fn () => $runner->probe(GitCommand::rangeCount(null, $missing), $path, $repo)), 'a non-probe shape gets no answer from probe()');
    }

    #[Test]
    public function exit_1_is_an_answer_only_for_the_filter_enumeration_and_the_three_probes(): void
    {
        $oid = str_repeat('a', 40);
        $answers = [
            'filterDrivers' => GitCommand::filterDrivers(),
            'commitExists'  => GitCommand::commitExists($oid),
            'isAncestor'    => GitCommand::isAncestor($oid, $oid),
            'mergeBase'     => GitCommand::mergeBase($oid, $oid),
        ];
        $others = [
            'revParse'        => GitCommand::revParse(),
            'countObjects'    => GitCommand::countObjects(),
            'status'          => GitCommand::status(),
            'lastCommit'      => GitCommand::lastCommit(),
            'recentSubjects'  => GitCommand::recentSubjects(),
            'commitCount'     => GitCommand::commitCount(1767225600),
            'lsFiles'         => GitCommand::lsFiles([]),
            'lsFilesPlain'    => GitCommand::lsFilesPlain([]),
            'initBare'        => GitCommand::initBare(sys_get_temp_dir().'/x'),
            'rangeSubjects'   => GitCommand::rangeSubjects(null, $oid),
            'rangeCount'      => GitCommand::rangeCount($oid, $oid),
            'diffNumstat'     => GitCommand::diffNumstat($oid, $oid),
            'raw'             => GitCommand::raw('merge-base', [$oid, $oid]),
        ];

        foreach ($answers as $name => $command) {
            $this->assertTrue($command->exitOneIsAnswer(), "{$name}: exit 1 is an answer");
        }
        foreach ($others as $name => $command) {
            $this->assertFalse($command->exitOneIsAnswer(), "{$name}: exit 1 is a failure");
        }
    }

    // ------------------------------------------------------------------
    // The empty tree.
    // ------------------------------------------------------------------

    #[Test]
    public function the_empty_tree_is_gits_own_for_each_object_format(): void
    {
        $sha1 = $this->builder->repo('sha1-repo');
        $sha256 = $this->builder->sha256();

        $this->assertSame($this->plainGit($sha1, ['hash-object', '-t', 'tree', '/dev/null']), GitRunner::emptyTree(40));
        $this->assertSame($this->plainGit($sha256, ['hash-object', '-t', 'tree', '/dev/null']), GitRunner::emptyTree(64));
        $this->assertSame(40, strlen(GitRunner::emptyTree(40)));
        $this->assertSame(64, strlen(GitRunner::emptyTree(64)));
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: string, 3: string} the repository and its three commits, oldest first */
    private function linearRepo(): array
    {
        $path = $this->builder->repo('linear');
        $c1 = $this->builder->head($path);
        $c2 = $this->builder->commit($path, 'second', ['README.md' => "hello\ntwo\n"]);
        $c3 = $this->builder->commit($path, 'third', ['README.md' => "hello\ntwo\nthree\n"]);

        return [$path, $c1, $c2, $c3];
    }

    /** A commit with no parent on its own branch (unrelated history); HEAD goes back where it was. */
    private function orphanCommit(string $path): string
    {
        $back = trim($this->plainGit($path, ['rev-parse', '--abbrev-ref', 'HEAD']));
        $this->plainGit($path, ['checkout', '-q', '--orphan', 'unrelated']);
        $this->plainGit($path, ['rm', '-rq', '--cached', '.']);
        file_put_contents($path.'/unrelated.txt', "u\n");
        $this->plainGit($path, ['add', 'unrelated.txt']);
        $this->plainGit($path, ['commit', '-q', '-m', 'unrelated']);
        $oid = $this->plainGit($path, ['rev-parse', 'HEAD']);
        $this->plainGit($path, ['checkout', '-q', '-f', $back === 'HEAD' ? '-' : $back]);
        @unlink($path.'/unrelated.txt');

        return $oid;
    }

    /** Plain git run by the test (hooks and fsmonitor off, no user config, fixed identity); its trimmed output. */
    private function plainGit(string $dir, array $args): string
    {
        $process = new Process(
            array_merge(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'core.fsmonitor=false', '-c', 'commit.gpgSign=false'], $args),
            $dir,
            [
                'GIT_CONFIG_GLOBAL'   => '/dev/null',
                'GIT_CONFIG_SYSTEM'   => '/dev/null',
                'GIT_AUTHOR_NAME'     => 'Fixture Author',
                'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
                'GIT_COMMITTER_NAME'  => 'Fixture Author',
                'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
            ],
        );
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function failureCodeOf(callable $call): ?string
    {
        try {
            $call();
        } catch (GitFailure $failure) {
            return $failure->code();
        }

        return null;
    }

    private function pointGitAtTheLoggingWrapper(string $path): void
    {
        config(['project-portfolio.git_binary' => $this->builder->bin('git-logging')]);
        $this->logPaths[] = $this->logPathFor($path);
    }

    private function verifiedRepo(string $path): GitRepository
    {
        return new GitRepository($path, $path.'/.git', $path.'/.git');
    }

    /** The wrapper log for a call whose cwd is $cwd. */
    private function logPathFor(string $cwd): string
    {
        return '/tmp/pp-git-logging-'.substr(hash('sha256', $cwd), 0, 20).'.log';
    }

    /** The common prefix with the verified git dir. */
    private function prefix(string $path, string $gitDir): string
    {
        return "--no-pager --no-optional-locks --git-dir={$gitDir} --work-tree={$path} "
            .'-c core.fsmonitor=false -c core.hooksPath=/dev/null -c core.untrackedCache=false '
            .'-c core.pager=cat -c log.showSignature=false -c gc.auto=0 -c maintenance.auto=false '
            .'-c protocol.allow=never -c safe.bareRepository=explicit -c submodule.recurse=false '
            .'-c status.submoduleSummary=false -c diff.external= -c safe.directory='.$path.' ';
    }

    /**
     * The logged calls in $cwd that carry the verified git dir (the filter
     * enumeration, which has none, is left out).
     *
     * @return list<array{args: string, env: array<string, string>}>
     */
    private function verifiedEntries(string $cwd): array
    {
        return array_values(array_filter(
            $this->logEntries($cwd),
            fn (array $e): bool => str_starts_with($e['args'], $this->prefix($cwd, $cwd.'/.git')),
        ));
    }

    /**
     * The wrapper log entries for calls in $cwd: each an args line and its
     * environment.
     *
     * @return list<array{args: string, env: array<string, string>}>
     */
    private function logEntries(string $cwd): array
    {
        $log = $this->logPathFor($cwd);
        $this->assertFileExists($log, 'the wrapper must log the call');
        $entries = [];
        $current = null;
        foreach (explode("\n", (string) file_get_contents($log)) as $line) {
            if (str_starts_with($line, 'args: ')) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = ['args' => substr($line, 6), 'env' => []];
                continue;
            }
            if ($current !== null && str_contains($line, '=')) {
                $at = (int) strpos($line, '=');
                $current['env'][substr($line, 0, $at)] = substr($line, $at + 1);
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }
}
