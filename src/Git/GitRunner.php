<?php

namespace ClarionApp\ProjectPortfolio\Git;

use ClarionApp\ProjectPortfolio\Notes\NumstatParser;
use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;
use ClarionApp\ProjectPortfolio\Scan\CheckTimeout;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The only place a git process is started. Every call is one of the
 * allowlisted `GitCommand` shapes (anything else throws before a process
 * starts), runs the real git from `project-portfolio.git_binary` with the
 * hardened common prefix, the replaced environment and a per-command timeout
 * inside the per-project deadline the caller passes in.
 *
 * Nothing from a project is ever started: the prefix disables the fsmonitor,
 * hooks, pager, signature checks, lazy fetch and every transport
 * (`protocol.allow=never`), and every filter driver the repository names is
 * neutralised by name before the call that would run it.
 */
final class GitRunner
{
    /** Driver names outside this set fail the check with `git_unsafe_config`. */
    private const DRIVER_NAME_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    /** A recent commit subject's length limit, in characters. */
    private const SUBJECT_MAX_CHARACTERS = 200;

    private string $gitBinary;

    private int $gitTimeoutSeconds;

    /** The per-project deadline (seconds since the epoch), passed in by the caller. */
    private ?float $deadline;

    /** The temporary empty HOME (and XDG_CONFIG_HOME) for the replaced environment. */
    private string $tempHome;

    /** Filter driver names, per project path (the enumeration runs once per check). */
    private array $filterNames = [];

    public function __construct(?float $deadline = null)
    {
        $this->gitBinary = (string) config('project-portfolio.git_binary', 'git');
        $this->gitTimeoutSeconds = (int) config('project-portfolio.git_timeout_seconds', 10);
        $this->deadline = $deadline;
        // Named `pp-home-*` (not `pp-git-*`): it lives for the runner's whole
        // lifetime, so it must not be mistaken for a leftover bare repository.
        $this->tempHome = sys_get_temp_dir().'/pp-home-'.bin2hex(random_bytes(8));
        if (!mkdir($this->tempHome, 0700, true) && !is_dir($this->tempHome)) {
            throw new RuntimeException('could not create the temporary git HOME');
        }
    }

    public function __destruct()
    {
        $this->removeTree($this->tempHome);
    }

    /**
     * The single entry point: validate $command against the allowlist (throw
     * before a process starts when it is not allowlisted), then launch the
     * hardened git and return its stdout.
     */
    public function run(GitCommand $command, string $path, ?GitRepository $repo = null, array $filterOverrides = []): string
    {
        $this->assertAllowlisted($command);
        $process = $this->processFor($command, $path, $repo, $filterOverrides);
        $this->runProcess($process);
        $this->assertSucceeded($process, $command);

        return $process->getOutput();
    }

    /**
     * The detection `rev-parse` (no `--git-dir`), verify the
     * top level is $path and the git and common directories lie inside an
     * allowed root, then `count-objects -v` and verify every `alternate:`
     * line lies inside an allowed root. Returns the verified repository.
     * Throws `git_outside_allowed` on a violation.
     */
    public function detect(string $path): GitRepository
    {
        $real = realpath($path);
        if ($real === false) {
            throw GitFailure::failed();
        }

        $lines = array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), explode("\n", $this->run(GitCommand::revParse(), $path))),
            static fn (string $line): bool => $line !== '',
        ));
        if (count($lines) < 3) {
            throw GitFailure::failed();
        }
        [$topLevel, $gitDir, $commonDir] = [$lines[0], $lines[1], $lines[2]];

        $realTop = realpath($topLevel);
        if ($realTop === false || $realTop !== $real) {
            throw GitFailure::failed();
        }
        $roots = AllowedRoots::resolved();
        $realGitDir = realpath($gitDir);
        $realCommonDir = realpath($commonDir);
        if ($realGitDir === false || !AllowedRoots::contains($realGitDir, $roots)
            || $realCommonDir === false || !AllowedRoots::contains($realCommonDir, $roots)
        ) {
            throw GitFailure::outsideAllowed();
        }

        $repo = new GitRepository($path, $gitDir, $commonDir);
        $objects = $this->run(GitCommand::countObjects(), $path, $repo);
        foreach (explode("\n", $objects) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, 'alternate:')) {
                continue;
            }
            $alternate = realpath(trim(substr($line, strlen('alternate:'))));
            if ($alternate === false || !AllowedRoots::contains($alternate, $roots)) {
                throw GitFailure::outsideAllowed();
            }
        }

        return $repo;
    }

    /** The filter driver names (the `config` enumeration, no `--git-dir`). */
    public function filterDrivers(string $path): array
    {
        return $this->filterNames($path);
    }

    /** `status --porcelain=v2 --branch -z …` (raw output for the StatusParser). */
    public function status(string $path, GitRepository $repo): string
    {
        return $this->run(GitCommand::status(), $path, $repo, $this->filterOverrides($path));
    }

    /** `log -1 …` (raw `oid\0time\0subject`). */
    public function lastCommit(string $path, GitRepository $repo): string
    {
        return $this->run(GitCommand::lastCommit(), $path, $repo, $this->filterOverrides($path));
    }

    /** `rev-list --count --since-as-filter=<ts> HEAD` (git ≥ 2.37). */
    public function commitCount(string $path, GitRepository $repo, int $sinceTs): int
    {
        return (int) trim($this->run(GitCommand::commitCount($sinceTs), $path, $repo, $this->filterOverrides($path)));
    }

    /**
     * `log -n 20 …`: the recent commit subjects, newest first, each with
     * control characters removed and cut to 200 characters. Empty
     * subjects are dropped. Needs a HEAD (an unborn branch fails).
     *
     * @return list<string>
     */
    public function recentSubjects(string $path, GitRepository $repo): array
    {
        return self::subjectsOf($this->run(GitCommand::recentSubjects(), $path, $repo, $this->filterOverrides($path)));
    }

    /**
     * `%s%x00` log output as subjects: control characters removed, each
     * cut to 200 characters, empty ones dropped.
     *
     * @return list<string>
     */
    private static function subjectsOf(string $output): array
    {
        $subjects = [];
        foreach (explode("\0", $output) as $i => $part) {
            // Each entry is `subject NUL` followed by git's line terminator.
            if ($i > 0 && str_starts_with($part, "\n")) {
                $part = substr($part, 1);
            }
            $subject = (string) TextCut::line($part, self::SUBJECT_MAX_CHARACTERS);
            if ($subject !== '') {
                $subjects[] = $subject;
            }
        }

        return $subjects;
    }

    /** The git-project file listing (streamed, capped). */
    public function lsFiles(string $path, GitRepository $repo, array $exclusions): FileList
    {
        return $this->streamLsFiles(GitCommand::lsFiles($exclusions), $path, $repo, $this->filterOverrides($path));
    }

    /**
     * The plain-directory file listing: create the temporary bare repository
     * with `init --bare -q` in the system temp dir, list through it, remove
     * it. Never touches the project.
     */
    public function lsFilesPlain(string $path, array $exclusions): FileList
    {
        $bare = sys_get_temp_dir().'/pp-git-'.bin2hex(random_bytes(8));
        try {
            $this->run(GitCommand::initBare($bare), sys_get_temp_dir());

            return $this->streamLsFiles(
                GitCommand::lsFilesPlain($exclusions),
                $path,
                new GitRepository($path, $bare, $bare),
                $this->filterOverrides($path),
            );
        } finally {
            $this->removeTree($bare);
        }
    }

    /**
     * Run an allowlisted command whose exit 1 is an answer (the three
     * history probes): `{exit, output}` for exit 0, and for exit 1 when
     * the command's exit 1 is an answer. Any other exit is `git_failed`.
     *
     * @return array{exit: int, output: string}
     */
    public function probe(GitCommand $command, string $path, GitRepository $repo): array
    {
        $this->assertAllowlisted($command);
        $process = $this->processFor($command, $path, $repo, $this->filterOverrides($path));
        $this->runProcess($process);
        $this->assertSucceeded($process, $command);

        return ['exit' => (int) $process->getExitCode(), 'output' => $process->getOutput()];
    }

    /** Whether $oid names a commit in the repository (false once it was garbage-collected). */
    public function commitExists(string $path, GitRepository $repo, string $oid): bool
    {
        return $this->probe(GitCommand::commitExists($oid), $path, $repo)['exit'] === 0;
    }

    /** Whether $old is an ancestor of $head (a commit is its own ancestor). */
    public function isAncestor(string $path, GitRepository $repo, string $old, string $head): bool
    {
        return $this->probe(GitCommand::isAncestor($old, $head), $path, $repo)['exit'] === 0;
    }

    /** The best common commit of $old and $head, or null when the histories share none. */
    public function mergeBase(string $path, GitRepository $repo, string $old, string $head): ?string
    {
        $answer = $this->probe(GitCommand::mergeBase($old, $head), $path, $repo);
        $oid = trim($answer['output']);

        return $answer['exit'] === 0 && $oid !== '' ? $oid : null;
    }

    /**
     * The subjects of `<from>..<head>` (or of every commit of `<head>` when
     * $from is null), newest first, at most 200, each with control
     * characters removed and cut to 200 characters. Pinned to the given
     * head, never the symbolic HEAD.
     *
     * @return list<string>
     */
    public function rangeSubjects(string $path, GitRepository $repo, ?string $from, string $head): array
    {
        return self::subjectsOf($this->run(GitCommand::rangeSubjects($from, $head), $path, $repo, $this->filterOverrides($path)));
    }

    /** The number of commits in `<from>..<head>` (or of every commit of `<head>` when $from is null). */
    public function rangeCount(string $path, GitRepository $repo, ?string $from, string $head): int
    {
        return (int) trim($this->run(GitCommand::rangeCount($from, $head), $path, $repo, $this->filterOverrides($path)));
    }

    /**
     * The numstat of `<from>` → `<to>`, streamed into NumstatParser. Once
     * the parser wants no more (after its entry limit), git is stopped
     * and the result says it was cut short.
     *
     * @return array{entries: list<array{path: string, added: ?int, removed: ?int, binary: bool}>, total_files: int, total_added: int, total_removed: int, binary_count: int, secret_count: int, cut_short: bool}
     */
    public function diffNumstat(string $path, GitRepository $repo, string $from, string $to): array
    {
        $command = GitCommand::diffNumstat($from, $to);
        $this->assertAllowlisted($command);
        $process = $this->processFor($command, $path, $repo, $this->filterOverrides($path));
        $parser = new NumstatParser();

        $stopped = false;
        $this->guardProcess(function () use ($process, $parser, &$stopped): void {
            $process->start();
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                if (!$parser->feed($chunk)) {
                    $stopped = true;
                    break;
                }
            }
            if ($stopped) {
                $process->stop(0);

                return;
            }
            $process->wait();
        });
        if (!$stopped) {
            $this->assertSucceeded($process, $command);
        }

        return $parser->result();
    }

    /** Git's empty tree id for an object format of $oidLength hex digits (64: SHA-256, otherwise SHA-1). */
    public static function emptyTree(int $oidLength): string
    {
        return $oidLength === 64
            ? '6ef19b41225c5369f1c104d45d8d85efa9b057b53b14b4b9b939dd74decc5321'
            : '4b825dc642cb6eb9a060e54bf8d69288fbee4904';
    }

    // ------------------------------------------------------------------

    /**
     * The allowlist gate: the command must be one of the named shapes, and
     * the `init --bare` target must be in the system temp dir. Throws
     * before a process starts.
     */
    private function assertAllowlisted(GitCommand $command): void
    {
        $expected = $command->expectedArgs();
        if ($expected === null
            || $command->subcommand() !== $expected[0]
            || $command->args() !== array_slice($expected, 1)
        ) {
            throw GitFailure::unsafeCommand();
        }
        if ($command->isBareInit()) {
            $target = $command->args()[2] ?? '';
            if ($target === '' || !str_starts_with($target, sys_get_temp_dir().'/')) {
                throw GitFailure::unsafeCommand();
            }
        }
    }

    /** The hardened process: the common prefix, the replaced environment, the timeout. */
    private function processFor(GitCommand $command, string $path, ?GitRepository $repo, array $filterOverrides): Process
    {
        $isInit = $command->isBareInit();

        $args = [$this->gitBinary];
        if (!$isInit) {
            $args[] = '--no-pager';
            $args[] = '--no-optional-locks';
            if ($repo !== null) {
                $args[] = '--git-dir='.$repo->gitDir;
            }
            $args[] = '--work-tree='.$path;
        }
        foreach ([
            'core.fsmonitor=false',
            'core.hooksPath=/dev/null',
            'core.untrackedCache=false',
            'core.pager=cat',
            'log.showSignature=false',
            'gc.auto=0',
            'maintenance.auto=false',
            'protocol.allow=never',
            'safe.bareRepository=explicit',
            'submodule.recurse=false',
            'status.submoduleSummary=false',
            'diff.external=',
            'safe.directory='.($isInit ? '' : $path),
        ] as $override) {
            $args[] = '-c';
            $args[] = $override;
        }
        foreach ($filterOverrides as $override) {
            $args[] = $override;
        }
        $args[] = $command->subcommand();
        foreach ($command->args() as $arg) {
            $args[] = $arg;
        }

        // A binary given as a path must exist; a bare name resolves over the
        // absolute PATH entries only (git runs with the project as its
        // working directory, so "." or a relative entry could run a file in
        // the project).
        $binary = self::resolveBinary($this->gitBinary, (string) getenv('PATH'));
        if ($binary === null) {
            throw GitFailure::missing();
        }
        $args[0] = $binary;

        $ceiling = $isInit ? $path : dirname($path);

        return new Process($args, $path, $this->envFor($ceiling), null, $this->timeoutFor());
    }

    /**
     * The executable for `git_binary`: a path is kept when it is a file; a
     * bare name is looked up in the absolute entries of $pathEnv only.
     */
    public static function resolveBinary(string $binary, string $pathEnv): ?string
    {
        if (str_contains($binary, '/')) {
            return is_file($binary) ? $binary : null;
        }
        foreach (self::absolutePathEntries($pathEnv) as $dir) {
            $candidate = $dir.'/'.$binary;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<string> the absolute entries of a PATH value. */
    private static function absolutePathEntries(string $pathEnv): array
    {
        return array_values(array_filter(
            explode(PATH_SEPARATOR, $pathEnv),
            static fn (string $dir): bool => str_starts_with($dir, '/'),
        ));
    }

    /** The replaced environment (PATH: the worker's absolute entries only). */
    private function envFor(string $ceiling): array
    {
        return [
            'PATH'                          => implode(PATH_SEPARATOR, self::absolutePathEntries((string) getenv('PATH'))),
            'HOME'                          => $this->tempHome,
            'XDG_CONFIG_HOME'               => $this->tempHome,
            'GIT_CONFIG_NOSYSTEM'           => '1',
            'GIT_CONFIG_GLOBAL'             => '/dev/null',
            'GIT_OPTIONAL_LOCKS'            => '0',
            'GIT_TERMINAL_PROMPT'           => '0',
            'GIT_NO_LAZY_FETCH'             => '1',
            'GIT_PAGER'                     => 'cat',
            'PAGER'                         => 'cat',
            'GIT_CEILING_DIRECTORIES'       => $ceiling,
            'GIT_DISCOVERY_ACROSS_FILESYSTEM' => '0',
            'LC_ALL'                        => 'C',
            'TZ'                            => 'UTC',
        ];
    }

    /**
     * The per-command timeout, bounded by the per-project deadline
     * (`check_seconds` bounds every git process). When the deadline has
     * already passed, the check is over: `CheckTimeout` (not
     * `git_timeout`, which is a single command outliving
     * `git_timeout_seconds` while the deadline still holds).
     */
    private function timeoutFor(): float
    {
        $timeout = (float) $this->gitTimeoutSeconds;
        if ($this->deadline !== null) {
            $remaining = $this->deadline - microtime(true);
            if ($remaining <= 0.0) {
                throw new CheckTimeout();
            }
            $timeout = min($timeout, $remaining);
        }

        return $timeout;
    }

    /**
     * Run $process, mapping its failure modes to `GitFailure`: a timeout is
     * `git_timeout`, a process the OS signalled away is `git_failed`, and a
     * process that could not be started (the binary is not runnable) is
     * `git_missing`.
     */
    private function runProcess(Process $process, ?callable $callback = null): void
    {
        $this->guardProcess(static function () use ($process, $callback): void {
            if ($callback === null) {
                $process->run();
            } else {
                $process->run($callback);
            }
        });
    }

    /** Run $work (which starts and drives a process), mapping the process failure modes as runProcess() does. */
    private function guardProcess(callable $work): void
    {
        try {
            $work();
        } catch (ProcessTimedOutException) {
            // The command was stopped. When the per-project deadline passed
            // while it ran, the check is over: `CheckTimeout`. When only
            // the per-command timeout lapsed (the deadline still holds), it
            // is `git_timeout`.
            if ($this->deadline !== null && microtime(true) >= $this->deadline) {
                throw new CheckTimeout();
            }
            throw GitFailure::timeout();
        } catch (ProcessSignaledException) {
            throw GitFailure::failed();
        } catch (ProcessStartFailedException) {
            throw GitFailure::missing();
        }
    }

    /**
     * A finished process that did not exit 0 is `git_failed` — except a
     * command whose exit 1 is an answer (the filter enumeration: "no filter
     * drivers"; the three history probes: "no").
     */
    private function assertSucceeded(Process $process, GitCommand $command): void
    {
        $exit = $process->getExitCode();
        if ($exit === 0 || ($exit === 1 && $command->exitOneIsAnswer())) {
            return;
        }
        throw GitFailure::failed();
    }

    /**
     * The filter driver names the repository's configuration names (the
     * enumeration reads configuration and runs nothing). Exit 1 means none.
     */
    private function filterNames(string $path): array
    {
        if (isset($this->filterNames[$path])) {
            return $this->filterNames[$path];
        }

        $process = $this->processFor(GitCommand::filterDrivers(), $path, null, []);
        $this->runProcess($process);
        $exit = $process->getExitCode();
        if ($exit !== 0 && $exit !== 1) {
            throw GitFailure::failed();
        }

        $names = [];
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (preg_match('/^filter\.([^.]+)\.(clean|smudge|process)$/i', trim($line), $m)) {
                $names[$m[1]] = true;
            }
        }
        $names = array_keys($names);
        sort($names);
        $this->filterNames[$path] = $names;

        return $names;
    }

    /**
     * The per-name filter overrides: for every driver name found, the
     * later calls add `-c filter.<name>.clean= -c filter.<name>.smudge=
     * -c filter.<name>.process= -c filter.<name>.required=false` (git treats
     * an empty command as "no filter"). A name outside the allowed set fails
     * with `git_unsafe_config` rather than being passed on.
     */
    private function filterOverrides(string $path): array
    {
        $names = $this->filterNames($path);
        foreach ($names as $name) {
            if (!preg_match(self::DRIVER_NAME_PATTERN, $name)) {
                throw GitFailure::unsafeConfig();
            }
        }

        $overrides = [];
        foreach ($names as $name) {
            foreach ([
                'filter.'.$name.'.clean=',
                'filter.'.$name.'.smudge=',
                'filter.'.$name.'.process=',
                'filter.'.$name.'.required=false',
            ] as $value) {
                $overrides[] = '-c';
                $overrides[] = $value;
            }
        }

        return $overrides;
    }

    /**
     * A streamed `ls-files`: the listed paths (NUL-separated) are collected
     * until the file cap; the `capped` flag is set when git offered more
     * than the cap.
     */
    private function streamLsFiles(GitCommand $command, string $path, GitRepository $repo, array $filterOverrides): FileList
    {
        $cap = max(1, (int) config('project-portfolio.file_cap', 5000));
        $paths = [];
        $capped = false;
        $pending = '';

        $process = $this->processFor($command, $path, $repo, $filterOverrides);
        $this->runProcess($process, static function (string $type, string $buffer) use (&$paths, &$capped, &$pending, $cap): void {
            if ($type !== Process::OUT) {
                return;
            }
            $pending .= $buffer;
            $parts = explode("\0", $pending);
            $pending = (string) array_pop($parts);
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }
                if (count($paths) < $cap) {
                    $paths[] = $part;
                } else {
                    $capped = true;
                }
            }
        });
        $this->assertSucceeded($process, $command);
        if ($pending !== '') {
            if (count($paths) < $cap) {
                $paths[] = $pending;
            } else {
                $capped = true;
            }
        }

        return new FileList($paths, $capped);
    }

    /** Remove a file, symlink or tree (the temporary HOME and bare repository). */
    private function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->removeTree($path.'/'.$name);
        }
        @rmdir($path);
    }
}
