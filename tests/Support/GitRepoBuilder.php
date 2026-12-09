<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Real git repositories in every shape the change-note tests need, built
 * on ProjectFixtures (its run root, `gitRepo`, `branch`, `symlink`,
 * `hostileHooks`, `bin` and cleanup are reused).
 *
 * Every command the builder runs uses the real git with the fixed identity,
 * the user's and system's config ignored, hooks, the fsmonitor and the
 * `hostile` filter turned off, and dates from a fixed sequence (one minute
 * apart, after the fixtures' initial commit), so the same steps always give
 * the same commit ids and a repository made `hostile()` never runs what it
 * names while it is being built. ProjectFixtures' own commit cannot be used
 * for this: it gives every commit one date and runs the repository's hooks.
 *
 * Object ids are read back with `rev-parse` run by the builder, never by
 * the code under test.
 *
 * The two wrappers in bin/ (`git-sleep-for`, `git-commit-on-log`) read a
 * control file whose path is derived from the working directory git is
 * started in (the project path), because GitRunner replaces the
 * environment. `sleepFor()` and `commitOnLog()` write that file and point
 * `project-portfolio.git_binary` at the wrapper.
 */
class GitRepoBuilder
{
    /** The fixed identity every commit is made with (the fixtures' own). */
    private const IDENTITY = [
        'GIT_AUTHOR_NAME'     => 'Fixture Author',
        'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
        'GIT_COMMITTER_NAME'  => 'Fixture Author',
        'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
    ];

    /** The fixtures' initial commit date; the builder's dates follow it. */
    private const FIRST_DATE = 1767225600; // 2026-01-01T00:00:00Z

    /** Names writeSecrets() writes: each matches the scan's secret patterns. */
    public const SECRET_NAMES = ['.env', 'id_rsa', 'server.pem'];

    private ProjectFixtures $fixtures;

    private int $dates = 0;

    /** @var list<string> control files and marker logs to remove at cleanup */
    private array $controlFiles = [];

    public function __construct(?ProjectFixtures $fixtures = null)
    {
        $this->fixtures = $fixtures ?? new ProjectFixtures();
    }

    public function fixtures(): ProjectFixtures
    {
        return $this->fixtures;
    }

    /** The run root every repository is built under (allow it as a root to add them). */
    public function root(): string
    {
        return $this->fixtures->root();
    }

    public function bin(string $name): string
    {
        return $this->fixtures->bin($name);
    }

    // ------------------------------------------------------------------
    // Repositories.
    // ------------------------------------------------------------------

    /** A repository on main with one initial commit (the fixtures' gitRepo). */
    public function repo(string $name = 'repo', ?string $initialFile = 'README.md', ?string $initialContent = "hello\n"): string
    {
        return $this->fixtures->gitRepo($name, $initialFile, $initialContent);
    }

    /** A plain directory (not a repository). */
    public function plainDir(string $name = 'plain'): string
    {
        return $this->fixtures->plainDir($name);
    }

    /** A repository on an unborn main branch: no commits at all. */
    public function noCommits(string $name = 'no-commits'): string
    {
        $dir = $this->fixtures->plainDir($name);
        $this->git($dir, ['init', '-q', '-b', 'main']);

        return $dir;
    }

    /** A SHA-256 object-format repository on main with one commit (64-hex ids). */
    public function sha256(string $name = 'sha256-repo'): string
    {
        $dir = $this->fixtures->plainDir($name);
        $this->git($dir, ['init', '-q', '-b', 'main', '--object-format=sha256']);
        $this->commit($dir, 'initial', ['README.md' => "hello\n"]);

        return $dir;
    }

    // ------------------------------------------------------------------
    // History.
    // ------------------------------------------------------------------

    /**
     * Write $files (path => content; null removes the file), stage
     * everything and make one commit with the next fixed date. Returns the
     * new head.
     *
     * @param array<string, string|null> $files
     */
    public function commit(string $dir, string $subject, array $files = []): string
    {
        $this->writeFiles($dir, $files);
        $this->git($dir, ['add', '-A']);
        $this->git($dir, ['commit', '-q', '--allow-empty', '-m', $subject], $this->nextDate());

        return $this->head($dir);
    }

    /**
     * commit() with an explicit author and committer date ($date, ISO
     * 8601 in UTC) instead of the next one of the sequence, for history
     * that spans years. Returns the new head.
     *
     * @param array<string, string|null> $files
     */
    public function commitAt(string $dir, string $date, string $subject, array $files = []): string
    {
        $this->writeFiles($dir, $files);
        $this->git($dir, ['add', '-A']);
        $this->git($dir, ['commit', '-q', '--allow-empty', '-m', $subject], $date);

        return $this->head($dir);
    }

    /**
     * Append $commits to the current branch in one `git fast-import`
     * process (for histories of hundreds of commits or tens of thousands
     * of files, which one commit() per step would make slow), each with the
     * next fixed date, then check the new head out. Each commit is
     * [subject, files], files mapping a path to its content (added or
     * replaced; nothing is removed). Returns the new head.
     *
     * @param list<array{0: string, 1: array<string, string>}> $commits
     */
    public function importCommits(string $dir, array $commits): string
    {
        $ref = $this->git($dir, ['symbolic-ref', 'HEAD']);
        $parent = $this->head($dir);
        $who = self::IDENTITY['GIT_COMMITTER_NAME'].' <'.self::IDENTITY['GIT_COMMITTER_EMAIL'].'>';

        $stream = '';
        foreach (array_values($commits) as $n => [$subject, $files]) {
            $this->dates++;
            $when = (self::FIRST_DATE + 60 * $this->dates).' +0000';
            $stream .= "commit {$ref}\n"
                ."author {$who} {$when}\n"
                ."committer {$who} {$when}\n"
                .'data '.strlen($subject)."\n{$subject}\n";
            if ($n === 0) {
                $stream .= "from {$parent}\n";
            }
            foreach ($files as $path => $content) {
                $stream .= "M 100644 inline {$path}\n".'data '.strlen($content)."\n{$content}\n";
            }
            $stream .= "\n";
        }

        $import = $this->process($dir, ['fast-import', '--quiet']);
        $import->setInput($stream);
        $import->mustRun();
        $this->git($dir, ['reset', '-q', '--hard', 'HEAD']);

        return $this->head($dir);
    }

    /** Replace the head commit with one of $subject (and the staged changes); returns the new head. */
    public function amend(string $dir, string $subject): string
    {
        $this->git($dir, ['add', '-A']);
        $this->git($dir, ['commit', '-q', '--amend', '--allow-empty', '-m', $subject], $this->nextDate());

        return $this->head($dir);
    }

    /** `rebase --onto $onto $upstream` of the current branch; returns the new head. */
    public function rebaseOnto(string $dir, string $onto, string $upstream): string
    {
        $this->git($dir, ['rebase', '-q', '--onto', $onto, $upstream], $this->nextDate());

        return $this->head($dir);
    }

    /** `merge --no-ff` of $branch into the current branch; returns the merge commit. */
    public function merge(string $dir, string $branch, string $subject): string
    {
        $this->git($dir, ['merge', '-q', '--no-ff', '--no-edit', '-m', $subject, $branch], $this->nextDate());

        return $this->head($dir);
    }

    /** Move the current branch (and the work tree) to $oid. */
    public function resetHard(string $dir, string $oid): void
    {
        $this->git($dir, ['reset', '-q', '--hard', $oid]);
    }

    /**
     * Make an unreachable commit disappear: expire every reflog and prune
     * every unreachable object now. The caller first moves every ref off it.
     */
    public function forgetCommit(string $dir, string $oid): void
    {
        $this->git($dir, ['reflog', 'expire', '--expire=now', '--expire-unreachable=now', '--all']);
        $this->git($dir, ['gc', '-q', '--prune=now']);

        $probe = $this->process($dir, ['cat-file', '-e', $oid.'^{commit}']);
        if ($probe->run() === 0) {
            throw new RuntimeException("commit {$oid} is still reachable and was not forgotten");
        }
    }

    /** Create a branch at HEAD (the fixtures' branch). */
    public function branch(string $dir, string $name): void
    {
        $this->fixtures->branch($dir, $name);
    }

    /** Switch to $ref, with hooks off. */
    public function checkout(string $dir, string $ref): void
    {
        $this->git($dir, ['checkout', '-q', $ref]);
    }

    /** Detach HEAD at $oid, with hooks off. */
    public function detach(string $dir, string $oid): void
    {
        $this->git($dir, ['checkout', '-q', '--detach', $oid]);
    }

    /** The current head's object id. */
    public function head(string $dir): string
    {
        return $this->git($dir, ['rev-parse', 'HEAD']);
    }

    // ------------------------------------------------------------------
    // Files.
    // ------------------------------------------------------------------

    /** A small binary file (NUL bytes) at $path, uncommitted. Returns $path. */
    public function binaryFile(string $dir, string $path, ?string $bytes = null): string
    {
        $this->writeFiles($dir, [$path => $bytes ?? "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\x01\0\x02\xff\xfe"]);

        return $path;
    }

    /**
     * `.env`, `id_rsa` and `server.pem` (under $subdir when given),
     * uncommitted; commit() them to have them committed. Returns their
     * paths relative to the project.
     *
     * @return list<string>
     */
    public function writeSecrets(string $dir, string $subdir = ''): array
    {
        $paths = [];
        foreach (self::SECRET_NAMES as $name) {
            $path = ($subdir === '' ? '' : $subdir.'/').$name;
            $this->writeFiles($dir, [$path => 'SECRET-'.strtoupper(bin2hex(random_bytes(4)))."\n"]);
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * A file git ignores, through the repository's own exclude list (no
     * ignore file is added to the project). Returns its name.
     */
    public function ignoredFile(string $dir, string $name = 'debug.log'): string
    {
        file_put_contents($dir.'/.git/info/exclude', '/'.$name."\n", FILE_APPEND);
        $this->writeFiles($dir, [$name => "ignored\n"]);

        return $name;
    }

    /**
     * A file outside the project and a link to it inside, uncommitted.
     *
     * @return array{0: string, 1: string} the link's name in the project, and the target
     */
    public function symlinkOutside(string $dir, string $linkName = 'outside-link'): array
    {
        $outside = $this->root().'/outside-'.bin2hex(random_bytes(4));
        mkdir($outside, 0700, true);
        $target = $outside.'/target.txt';
        file_put_contents($target, 'OUTSIDE-'.bin2hex(random_bytes(4))."\n");
        $this->fixtures->symlink($dir, $linkName, $target);

        return [$linkName, $target];
    }

    // ------------------------------------------------------------------
    // Hostile configuration.
    // ------------------------------------------------------------------

    /**
     * Point every program a repository can name at bin/marker: a textconv
     * and a clean/smudge filter for every path, the fsmonitor, the pager,
     * the external diff, and a hook (the fixtures' hostileHooks). Any git
     * that honours one of them leaves a marker log (markerRan()).
     */
    public function hostile(string $dir): void
    {
        $marker = $this->bin('marker');
        file_put_contents($dir.'/.git/info/attributes', "* filter=hostile diff=hostile\n", FILE_APPEND);
        foreach ([
            'filter.hostile.clean'  => $marker,
            'filter.hostile.smudge' => $marker,
            'diff.hostile.textconv' => $marker,
            'core.fsmonitor'        => $marker,
            'core.pager'            => $marker,
            'diff.external'         => $marker,
        ] as $key => $value) {
            $this->git($dir, ['config', $key, $value]);
        }
        $this->fixtures->hostileHooks($dir, 'post-index-change');
        $this->controlFiles[] = $this->markerLog($dir);
    }

    /** The marker's log for a program git started in $dir (its fallback, derived from the working directory). */
    public function markerLog(string $dir): string
    {
        return '/tmp/pp-marker-'.substr(hash('sha256', $dir), 0, 20).'.log';
    }

    public function markerRan(string $dir): bool
    {
        return is_file($this->markerLog($dir));
    }

    // ------------------------------------------------------------------
    // Wrappers.
    // ------------------------------------------------------------------

    /**
     * Make bin/git-sleep-for wait $seconds before each git call in $dir
     * whose subcommand is one of $subcommands (others run at once), and
     * point `project-portfolio.git_binary` at it. Returns the wrapper.
     *
     * @param list<string> $subcommands
     */
    public function sleepFor(string $dir, float $seconds, array $subcommands): string
    {
        $control = $this->controlPath('git-sleep-for', $dir);
        file_put_contents($control, $seconds."\n".implode(' ', $subcommands)."\n");

        return $this->useWrapper('git-sleep-for');
    }

    /**
     * Make bin/git-commit-on-log add one empty commit of $subject to $dir's
     * current branch at the first `log` call started there (none after),
     * and point `project-portfolio.git_binary` at it. Returns the wrapper.
     */
    public function commitOnLog(string $dir, string $subject = 'Committed during the gather'): string
    {
        $control = $this->controlPath('git-commit-on-log', $dir);
        @unlink($control.'.done');
        file_put_contents($control, $subject."\n");
        $this->controlFiles[] = $control.'.done';

        return $this->useWrapper('git-commit-on-log');
    }

    /** Remove the run root and every control file and marker log this builder created. */
    public function cleanup(): void
    {
        foreach ($this->controlFiles as $file) {
            @unlink($file);
        }
        $this->controlFiles = [];
        $this->fixtures->cleanup();
    }

    // ------------------------------------------------------------------

    private function useWrapper(string $name): string
    {
        $wrapper = $this->bin($name);
        config(['project-portfolio.git_binary' => $wrapper]);

        return $wrapper;
    }

    /** The control file a wrapper started in $dir reads (the same derivation as the wrapper's). */
    private function controlPath(string $wrapper, string $dir): string
    {
        $path = '/tmp/pp-'.$wrapper.'-'.substr(hash('sha256', $dir), 0, 20).'.ctl';
        $this->controlFiles[] = $path;

        return $path;
    }

    /** @param array<string, string|null> $files */
    private function writeFiles(string $dir, array $files): void
    {
        foreach ($files as $path => $content) {
            $full = $dir.'/'.$path;
            if ($content === null) {
                @unlink($full);
                continue;
            }
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0700, true);
            }
            file_put_contents($full, $content);
        }
    }

    /** The next date of the fixed sequence, one minute after the last. */
    private function nextDate(): string
    {
        $this->dates++;

        return gmdate('Y-m-d\TH:i:s\Z', self::FIRST_DATE + 60 * $this->dates);
    }

    /** Run git in $dir (hooks, fsmonitor and the hostile filter off); its trimmed output. */
    private function git(string $dir, array $args, ?string $date = null): string
    {
        $process = $this->process($dir, $args, $date);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function process(string $dir, array $args, ?string $date = null): Process
    {
        $date ??= gmdate('Y-m-d\TH:i:s\Z', self::FIRST_DATE + 60 * max(1, $this->dates));
        $process = new Process(
            array_merge([
                'git',
                '-c', 'core.hooksPath=/dev/null',
                '-c', 'core.fsmonitor=false',
                '-c', 'core.pager=cat',
                '-c', 'diff.external=',
                '-c', 'filter.hostile.clean=',
                '-c', 'filter.hostile.smudge=',
                '-c', 'filter.hostile.required=false',
                '-c', 'gc.auto=0',
                '-c', 'commit.gpgSign=false',
            ], $args),
            $dir,
            self::IDENTITY + [
                'GIT_AUTHOR_DATE'    => $date,
                'GIT_COMMITTER_DATE' => $date,
                'GIT_CONFIG_GLOBAL'  => '/dev/null',
                'GIT_CONFIG_SYSTEM'  => '/dev/null',
                'GIT_EDITOR'         => 'true',
            ],
        );
        $process->setTimeout(120);

        return $process;
    }
}
