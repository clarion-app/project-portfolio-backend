<?php

namespace Tests\Unit\Git;

use ClarionApp\ProjectPortfolio\Git\GitCommand;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * `GitRunner::recentSubjects()` is one more allowlisted call: through the
 * logging wrapper it starts git with the hardened prefix, the verified git
 * dir and exactly `log -n 20 --no-show-signature --format=%s%x00`; any
 * other `log` shape is still refused before a process starts. The
 * subjects come back newest first, at most 20, with control characters
 * removed and each cut to 200 characters.
 */
class RecentSubjectsAllowlistTest extends TestCase
{
    private ProjectFixtures $fixtures;

    /** The wrapper log paths this test reads, removed in tearDown. */
    private array $logPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        foreach ($this->logPaths as $log) {
            @unlink($log);
        }
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    #[Test]
    public function recent_subjects_starts_git_with_the_verified_git_dir_and_exactly_its_arguments(): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();

        $runner->recentSubjects($path, $this->verifiedRepo($path));

        $entries = array_values(array_filter(
            $this->logEntries($path),
            static fn (array $e): bool => str_contains($e['args'], ' log '),
        ));
        $this->assertCount(1, $entries, 'one log process is started');
        $this->assertSame(
            $this->prefix($path, $path.'/.git').'log -n 20 --no-show-signature --format=%s%x00',
            $entries[0]['args'],
        );
        $this->assertSame('/dev/null', $entries[0]['env']['GIT_CONFIG_GLOBAL'] ?? null, 'the replaced environment');
        $this->assertSame('1', $entries[0]['env']['GIT_CONFIG_NOSYSTEM'] ?? null, 'the replaced environment');
        $this->assertSame(dirname($path), $entries[0]['env']['GIT_CEILING_DIRECTORIES'] ?? null, 'the ceiling is the parent of the project');
    }

    #[Test]
    public function the_subjects_are_the_last_20_newest_first(): void
    {
        $path = $this->fixtures->gitRepo('repo', 'README.md', 'v0'); // subject "initial"
        for ($i = 1; $i <= 24; $i++) {
            file_put_contents($path.'/README.md', 'v'.$i);
            $this->fixtures->commit($path, sprintf('Change %02d', $i));
        }

        $subjects = (new GitRunner())->recentSubjects($path, $this->verifiedRepo($path));

        $expected = [];
        for ($i = 24; $i >= 5; $i--) {
            $expected[] = sprintf('Change %02d', $i);
        }
        $this->assertSame($expected, $subjects);
    }

    #[Test]
    public function subjects_have_control_characters_removed_and_are_cut_to_200_characters(): void
    {
        $path = $this->fixtures->gitRepo('repo', 'README.md', 'v0');
        file_put_contents($path.'/README.md', 'v1');
        $this->fixtures->commit($path, "Colour \x1b[31mred\x1b[0m and a bell\x07 here");
        file_put_contents($path.'/README.md', 'v2');
        $this->fixtures->commit($path, str_repeat("\u{E9}", 300));

        $subjects = (new GitRunner())->recentSubjects($path, $this->verifiedRepo($path));

        $this->assertSame(
            [str_repeat("\u{E9}", 200), 'Colour [31mred[0m and a bell here', 'initial'],
            $subjects,
        );
    }

    /**
     * Any other `log` shape is refused before a process starts.
     *
     * @param list<string> $args
     */
    #[DataProvider('otherLogShapes')]
    #[Test]
    public function any_other_log_shape_throws_before_a_process_starts(array $args): void
    {
        $path = $this->fixtures->gitRepo('repo');
        $this->pointGitAtTheLoggingWrapper($path);
        $runner = new GitRunner();
        $log = $this->logPathFor($path);
        $before = is_file($log) ? filesize($log) : 0;

        $threw = false;
        try {
            $runner->run(GitCommand::raw('log', $args), $path, $this->verifiedRepo($path));
        } catch (\Throwable) {
            $threw = true;
        }

        $this->assertTrue($threw, 'log '.implode(' ', $args).' is not on the allowlist');
        $this->assertSame($before, is_file($log) ? filesize($log) : 0, 'no process started (the wrapper log is unchanged)');
    }

    /** @return array<string, array{0: list<string>}> */
    public static function otherLogShapes(): array
    {
        return [
            'the same arguments through the probe' => [['-n', '20', '--no-show-signature', '--format=%s%x00']],
            'a larger count'                        => [['-n', '1000', '--no-show-signature', '--format=%s%x00']],
            'signatures shown'                      => [['-n', '20', '--format=%s%x00']],
            'patches'                               => [['-n', '20', '--no-show-signature', '-p']],
            'bodies'                                => [['-n', '20', '--no-show-signature', '--format=%B%x00']],
            'an extra argument'                     => [['-n', '20', '--no-show-signature', '--format=%s%x00', '--all']],
        ];
    }

    // ------------------------------------------------------------------

    private function pointGitAtTheLoggingWrapper(string $path): void
    {
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-logging')]);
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
