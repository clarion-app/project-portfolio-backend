<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Builds real directories and real git repositories under a per-test run root
 * in the system temp dir, using the real git binary.
 *
 * Every git invocation runs with a fixed author/committer identity and a fixed
 * commit date, and with the user's and system's gitconfig ignored, so a given
 * sequence of operations always produces the same commit ids. The run root is
 * removed by cleanup(), which first restores any mode-000 tree so it can be
 * deleted.
 *
 * The hostile-* builders point a repository's git config at the wrapper scripts
 * in bin/ (a hanging fsmonitor, filter, pager, gpg.program, hooks, or a
 * submodule with its own fsmonitor) so a later test can drive a real git
 * command into those failure modes.
 */
class ProjectFixtures
{
    /** The fixed identity and date every commit is made with. */
    private const IDENTITY = [
        'GIT_AUTHOR_NAME'     => 'Fixture Author',
        'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
        'GIT_COMMITTER_NAME'  => 'Fixture Author',
        'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
        'GIT_AUTHOR_DATE'     => '2026-01-01T00:00:00Z',
        'GIT_COMMITTER_DATE'  => '2026-01-01T00:00:00Z',
    ];

    private string $root;

    /** Paths chmod'd to 000, mapped to their original mode, so cleanup can restore them. */
    private array $modeRestores = [];

    public function __construct()
    {
        $this->root = sys_get_temp_dir().'/project-portfolio-tests/'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    public function root(): string
    {
        return $this->root;
    }

    /** The directory holding the wrapper scripts (git-logging, git-sleep, …). */
    public function binDir(): string
    {
        return __DIR__.'/bin';
    }

    public function bin(string $name): string
    {
        return __DIR__.'/bin/'.$name;
    }

    /** A plain directory (not a git repository). */
    public function plainDir(string $name = 'plain'): string
    {
        $dir = $this->root.'/'.$name;
        mkdir($dir, 0700, true);

        return $dir;
    }

    /**
     * A git repository on branch main. With an initial file, that file is
     * committed under the fixed identity and date; the returned path is the
     * working tree.
     */
    public function gitRepo(
        string $name = 'repo',
        ?string $initialFile = 'README.md',
        ?string $initialContent = 'hello',
    ): string {
        $dir = $this->plainDir($name);
        $this->runGit($dir, ['init', '-b', 'main']);

        if ($initialFile !== null) {
            file_put_contents($dir.'/'.$initialFile, $initialContent);
            $this->commit($dir, 'initial');
        }

        return $dir;
    }

    /** Stage everything and make one commit under the fixed identity and date. */
    public function commit(string $dir, string $message): string
    {
        $this->runGit($dir, ['add', '-A']);
        $this->runGit($dir, ['commit', '-m', $message]);

        return $this->runGit($dir, ['rev-parse', 'HEAD']);
    }

    /** Create a branch at HEAD. */
    public function branch(string $dir, string $name): void
    {
        $this->runGit($dir, ['branch', $name]);
    }

    /** Move HEAD to $ref (a branch, tag, or commit). */
    public function checkout(string $dir, string $ref): void
    {
        $this->runGit($dir, ['checkout', $ref]);
    }

    /** Detach HEAD at $commit. */
    public function detach(string $dir, string $commit): void
    {
        $this->runGit($dir, ['checkout', '--detach', $commit]);
    }

    /** The current branch name (empty when detached). */
    public function currentBranch(string $dir): string
    {
        return $this->runGit($dir, ['rev-parse', '--abbrev-ref', 'HEAD']);
    }

    /**
     * Create a bare repository, add it as `origin` in $workDir, and push the
     * current branch with upstream tracking. Returns the bare repo path.
     */
    public function bareRemoteWithUpstream(string $workDir, string $remoteName = 'origin'): string
    {
        $bare = $this->root.'/'.basename($workDir).'-bare';
        $this->runGit($this->root, ['init', '--bare', $bare]);
        // The isolated environment (gitEnv) hides the global init.defaultBranch,
        // so the bare's HEAD defaults to `master`; align it with the workDir's
        // branch so a clone checks out the branch the remote actually has.
        $branch = $this->runGit($workDir, ['rev-parse', '--abbrev-ref', 'HEAD']);
        $this->runGit($bare, ['symbolic-ref', 'HEAD', 'refs/heads/'.$branch]);
        $this->runGit($workDir, ['remote', 'add', $remoteName, $bare]);
        $this->runGit($workDir, ['push', '-u', $remoteName, 'HEAD']);

        return $bare;
    }

    /** A standalone bare repository (no working tree). */
    public function bareRepository(string $name = 'bare'): string
    {
        $bare = $this->root.'/'.$name;
        $this->runGit($this->root, ['init', '--bare', $bare]);

        return $bare;
    }

    /** Add $subRepo (a working repository) to $parentDir as a submodule. */
    public function addSubmodule(string $parentDir, string $subRepo, string $name): string
    {
        // git blocks the `file` transport for submodules by default; allow it
        // for the fixture's local-path submodule.
        $process = new Process(
            ['git', '-c', 'protocol.file.allow=always', 'submodule', 'add', $subRepo, $name],
            $parentDir,
            $this->gitEnv(),
        );
        $process->setTimeout(120);
        $process->mustRun();

        return $parentDir.'/'.$name;
    }

    /** Create a symlink inside $dir pointing at $target. */
    public function symlink(string $dir, string $linkName, string $target): string
    {
        $path = $dir.'/'.$linkName;
        if (!symlink($target, $path)) {
            throw new RuntimeException("could not create symlink {$path}");
        }

        return $path;
    }

    /** Create a named pipe inside $dir. */
    public function fifo(string $dir, string $name): string
    {
        $path = $dir.'/'.$name;
        $this->shell('mkfifo '.escapeshellarg($path));

        return $path;
    }

    /**
     * Recursively make $dir and everything under it mode 000, remembering each
     * path's original mode so cleanup can restore it (a chmod -R cannot descend
     * into a 000 directory, so the modes are restored explicitly instead).
     */
    public function chmod000(string $dir): void
    {
        // Collect every path first (while the tree is still readable), then
        // chmod deepest-first: a directory must stay accessible while its
        // entries are chmoded, so the parent is chmoded last.
        $paths = $this->collectAllPaths($dir);
        usort($paths, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));

        foreach ($paths as $path) {
            $this->modeRestores[$path] = fileperms($path) & 0777;
            chmod($path, 0000);
        }
    }

    // ------------------------------------------------------------------
    // Hostile git config builders (point a repo's config at bin/ wrappers).
    // ------------------------------------------------------------------

    /** core.fsmonitor → the hanging helper: any status/ls-files that consults it blocks. */
    public function hostileFsmonitor(string $dir): void
    {
        $this->runGit($dir, ['config', 'core.fsmonitor', $this->bin('git-sleep')]);
    }

    /**
     * A clean+smudge filter applied to every path (via .git/info/attributes)
     * whose commands hang: git add / checkout blocks.
     */
    public function hostileFilter(string $dir): void
    {
        file_put_contents($dir.'/.git/info/attributes', "* filter=hostile\n");
        $this->runGit($dir, ['config', 'hostile.clean', $this->bin('git-sleep')]);
        $this->runGit($dir, ['config', 'hostile.smudge', $this->bin('git-sleep')]);
    }

    /** core.pager → the hanging helper: any paged command (log, show) blocks. */
    public function hostilePager(string $dir): void
    {
        $this->runGit($dir, ['config', 'core.pager', $this->bin('git-sleep')]);
    }

    /** log.showSignature + gpg.program → the hanging helper: git log blocks. */
    public function hostileGpg(string $dir): void
    {
        $this->runGit($dir, ['config', 'log.showSignature', 'true']);
        $this->runGit($dir, ['config', 'gpg.program', $this->bin('git-sleep')]);
    }

    /**
     * core.hooksPath → a directory whose pre-commit hook runs the marker
     * (recorded, succeeds) so a test can prove a hook fired.
     */
    public function hostileHooks(string $dir, string $hook = 'pre-commit'): void
    {
        $hooks = $this->root.'/'.basename($dir).'-hooks';
        mkdir($hooks, 0700, true);
        file_put_contents($hooks.'/'.$hook, "#!/bin/sh\n".escapeshellarg($this->bin('marker'))." \"$*\"\n");
        chmod($hooks.'/'.$hook, 0700);
        $this->runGit($dir, ['config', 'core.hooksPath', $hooks]);
    }

    /**
     * Add a submodule (from a fresh working repo) and give the submodule its
     * own hanging fsmonitor. Returns the submodule's working tree.
     */
    public function submoduleWithHostileFsmonitor(string $parentDir, string $name = 'sub'): string
    {
        $subRepo = $this->gitRepo($name.'-source', 'sub.txt', 'sub');
        $subDir = $this->addSubmodule($parentDir, $subRepo, $name);
        $this->runGit($subDir, ['config', 'core.fsmonitor', $this->bin('git-sleep')]);

        return $subDir;
    }

    // ------------------------------------------------------------------
    // Cleanup and process helpers.
    // ------------------------------------------------------------------

    /**
     * Remove the whole run root. Any mode-000 tree is restored first —
     * parents before children, so each directory is accessible before its
     * entries are touched — so the removal can proceed.
     */
    public function cleanup(): void
    {
        if (!is_dir($this->root)) {
            return;
        }

        $paths = array_keys($this->modeRestores);
        usort($paths, static fn (string $a, string $b): int => substr_count($a, '/') <=> substr_count($b, '/'));
        foreach ($paths as $path) {
            @chmod($path, $this->modeRestores[$path]);
        }
        $this->modeRestores = [];

        $this->shell('rm -rf '.escapeshellarg($this->root));
    }

    /** $dir and, recursively, every entry under it (including .git). */
    private function collectAllPaths(string $dir): array
    {
        $paths = [$dir];

        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $dir.'/'.$name;
            if (is_dir($path)) {
                $paths = array_merge($paths, $this->collectAllPaths($path));
            } else {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** Run git in $cwd with the fixed identity/date and an isolated config. */
    private function runGit(string $cwd, array $args, ?array $env = null): string
    {
        $process = new Process(array_merge(['git'], $args), $cwd, $this->gitEnv($env));
        $process->setTimeout(120);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function gitEnv(?array $extra = null): array
    {
        return ($extra ?? []) + self::IDENTITY + [
            // Ignore the user's and system's gitconfig so results depend only
            // on the repository's own config and the fixed identity/date.
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
        ];
    }

    private function shell(string $command): void
    {
        $process = Process::fromShellCommandline($command);
        $process->setTimeout(120);
        $process->mustRun();
    }
}
