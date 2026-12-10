<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Real repositories with real remotes for the pull tests, built on
 * GitRepoBuilder (its run root inside the allowed roots, its dated commits,
 * its `detach`, its hooks-off commands and its cleanup are reused).
 *
 * - bareRemote() / clone() / pusher() / pushCommits(): a bare remote
 *   inside the run root, a clone that tracks its `main`, and a second clone
 *   that commits and pushes;
 * - refusal($case): each repository state a pull must refuse, produced by
 *   real git operations (REFUSALS);
 * - hostileCase($vector) / hostileControl($vector): a clone with one
 *   program-naming or transport setting (VECTORS) set with its real key and
 *   a pushed commit waiting; the control runs the same fetch and merge with
 *   plain git on an identical copy and reports what ran, so a test proves
 *   the vector live before proving the pull ran none;
 * - the test wrappers (bin/): each helper writes its control file, derived
 *   from the directory git is started in exactly as the wrapper derives it,
 *   and points `project-portfolio.git_binary` (or `timeout_binary`) at it.
 *
 * Every command the builder itself runs uses the real git with the fixed
 * identity, the user's and system's config ignored, and hooks, the
 * fsmonitor and every filter it set turned off. Object ids are read back
 * with `rev-parse` run by the builder, never by the code under test.
 */
final class PullRepoBuilder
{
    /** The repository states a pull refuses (refusal()). */
    public const REFUSALS = [
        'diverged',
        'unstaged_overlap',
        'staged_overlap',
        'untracked_in_way',
        'ignored_in_way',
        'file_where_directory',
        'no_upstream',
        'no_remote',
        'upstream_local',
        'detached',
        'unborn_with_upstream',
        'merge_in_progress',
        'rebase_merge',
        'rebase_apply',
        'cherry_pick',
        'revert',
        'bisect',
        'index_lock',
        'upstream_deleted',
        'force_pushed',
        'shallow',
        'shallow_update',
        'partial_clone',
        'filtered_current',
        'filtered_new',
    ];

    /**
     * Every setting a repository can use to name a program or to redirect
     * or weaken the transport, by name:
     * the remote it needs (local path, an http stand-in, a dead ssh or
     * git:// address) and what the control runs (fetch then merge, a diff,
     * a rev-list).
     *
     * @var array<string, array{remote: string, op: string}>
     */
    public const VECTORS = [
        'hook.reference-transaction' => ['remote' => 'local', 'op' => 'merge'],
        'hook.post-merge'            => ['remote' => 'local', 'op' => 'merge'],
        'hook.pre-merge-commit'      => ['remote' => 'local', 'op' => 'merge'],
        'hook.post-checkout'         => ['remote' => 'local', 'op' => 'merge'],
        'hook.post-index-change'     => ['remote' => 'local', 'op' => 'merge'],
        'core.hooksPath'             => ['remote' => 'local', 'op' => 'merge'],
        'core.fsmonitor'             => ['remote' => 'local', 'op' => 'merge'],
        'remote.uploadpack'          => ['remote' => 'local', 'op' => 'merge'],
        'core.alternateRefsCommand'  => ['remote' => 'local', 'op' => 'merge'],
        'core.sshCommand'            => ['remote' => 'ssh-dead', 'op' => 'merge'],
        'core.gitProxy'              => ['remote' => 'git-dead', 'op' => 'merge'],
        'credential.helper'          => ['remote' => 'http-401', 'op' => 'merge'],
        'credential.url.helper'      => ['remote' => 'http-401', 'op' => 'merge'],
        'credential.include'         => ['remote' => 'http-401', 'op' => 'merge'],
        'core.askPass'               => ['remote' => 'http-401', 'op' => 'merge'],
        'url.insteadOf'              => ['remote' => 'local', 'op' => 'merge'],
        'remote.vcs'                 => ['remote' => 'local', 'op' => 'merge'],
        'filter.new-commit'          => ['remote' => 'local', 'op' => 'merge'],
        'merge.autoStash'            => ['remote' => 'local', 'op' => 'merge'],
        'merge.verifySignatures'     => ['remote' => 'local', 'op' => 'merge'],
        'diff.external'              => ['remote' => 'local', 'op' => 'diff'],
        'core.pager'                 => ['remote' => 'local', 'op' => 'diff'],
        'submodule.recurse'          => ['remote' => 'local', 'op' => 'merge'],
        'gc.auto'                    => ['remote' => 'local', 'op' => 'merge'],
        'diff.textconv'              => ['remote' => 'local', 'op' => 'diff'],
        'diff.command'               => ['remote' => 'local', 'op' => 'diff'],
        'merge.driver'               => ['remote' => 'local', 'op' => 'merge'],
        'hook.config'                => ['remote' => 'local', 'op' => 'merge'],
        'replace.ref'                => ['remote' => 'local', 'op' => 'rev-list'],
        'fetch.bundleURI'            => ['remote' => 'http-smart', 'op' => 'merge'],
        'fetch.bundleURI.file'       => ['remote' => 'local', 'op' => 'merge'],
        'http.proxy'                 => ['remote' => 'http-smart', 'op' => 'merge'],
        'remote.proxy'               => ['remote' => 'http-smart', 'op' => 'merge'],
        'http.extraHeader'           => ['remote' => 'http-smart', 'op' => 'merge'],
        'http.cookieFile'            => ['remote' => 'http-smart', 'op' => 'merge'],
        'http.url.sslVerify'         => ['remote' => 'http-smart', 'op' => 'merge'],
        'credential.username'        => ['remote' => 'http-401', 'op' => 'merge'],
    ];

    /**
     * Variables the test process may carry that would answer git's
     * prompts or offer the developer's keys; `false` removes an inherited
     * variable from a Symfony Process.
     */
    public const WITHOUT_INHERITED = [
        'GIT_ASKPASS'   => false,
        'SSH_ASKPASS'   => false,
        'SSH_AUTH_SOCK' => false,
    ];

    /** The account helper's secret (a credential that can travel). */
    public const ACCOUNT_SECRET = 'ACCOUNT-SECRET-123';

    public const ACCOUNT_USER = 'account-user';

    /** The extra header a hostile repository adds to every http request. */
    public const EXTRA_HEADER = 'X-Pp-Hostile';

    private GitRepoBuilder $builder;

    private int $serial = 0;

    /** @var list<string>|null the tty-probe logs that existed before ttyProbe() was first used */
    private ?array $probeLogsBefore = null;

    /** @var list<string> control files, logs and homes to remove at cleanup */
    private array $controlFiles = [];

    /** @var list<HttpStandIn|SilentListener|SshServer> */
    private array $standIns = [];

    public function __construct(?GitRepoBuilder $builder = null)
    {
        $this->builder = $builder ?? new GitRepoBuilder();
    }

    public function builder(): GitRepoBuilder
    {
        return $this->builder;
    }

    /** The run root every repository is built under (allow it as a root). */
    public function root(): string
    {
        return $this->builder->root();
    }

    public function bin(string $name): string
    {
        return $this->builder->bin($name);
    }

    // ------------------------------------------------------------------
    // Remotes and clones.
    // ------------------------------------------------------------------

    /**
     * A bare repository `<root>/<name>.git` whose `main` holds one initial
     * commit (README.md), and which serves partial clones.
     */
    public function bareRemote(string $name = 'remote'): string
    {
        $seed = $this->builder->repo($name.'-seed');
        $bare = $this->root().'/'.$name.'.git';
        $this->git($this->root(), ['clone', '-q', '--bare', '--no-hardlinks', $seed, $bare]);
        $this->git($bare, ['config', 'uploadpack.allowFilter', 'true']);
        $this->git($bare, ['config', 'uploadpack.allowAnySHA1InWant', 'true']);

        return $bare;
    }

    /**
     * A clone of $remote at `<root>/<name>` on `main`, tracking
     * `origin/main`. $options are extra `git clone` options; with any of
     * them the remote is addressed as `file://` (git ignores --depth and
     * --filter for a plain path).
     *
     * @param list<string> $options
     */
    public function clone(string $remote, string $name = 'clone', array $options = []): string
    {
        $dir = $this->root().'/'.$name;
        $source = $options === [] ? $remote : 'file://'.$remote;
        $this->git($this->root(), array_merge(['clone', '-q', '--no-hardlinks'], $options, [$source, $dir]));

        return $dir;
    }

    /** A second clone of $remote that commits and pushes. */
    public function pusher(string $remote, string $name = 'pusher'): string
    {
        return $this->clone($remote, $name);
    }

    /**
     * Make $n commits in $pusher on its current branch and push them to
     * `origin/<branch>`. The first commit writes $files (path => content,
     * null removes) too; every commit writes its own `pushed-<k>.txt`.
     * Returns the pushed head.
     *
     * @param array<string, string|null> $files
     */
    public function pushCommits(string $pusher, int $n = 1, array $files = [], string $branch = 'main'): string
    {
        for ($i = 1; $i <= $n; $i++) {
            $k = ++$this->serial;
            $this->builder->commit($pusher, "Pushed commit {$k}", ($i === 1 ? $files : []) + ["pushed-{$k}.txt" => "pushed {$k}\n"]);
        }
        $this->git($pusher, ['push', '-q', 'origin', 'HEAD:refs/heads/'.$branch]);

        return $this->head($pusher);
    }

    /** Set `remote.<remote>.url` of $dir to $address (any form, credentials included). */
    public function remoteAddress(string $dir, string $address, string $remote = 'origin'): void
    {
        $this->git($dir, ['config', 'remote.'.$remote.'.url', $address]);
    }

    /**
     * Add a submodule `sub` (a fresh repository with its own bare remote
     * inside the run root) to $pusher's `main`, push it, then bring $dir up
     * to that commit with its submodule checked out (plain git). Returns
     * the submodule's bare remote.
     */
    public function withSubmodule(string $dir, string $pusher): string
    {
        $subRemote = $this->bareRemote('sub-'.(++$this->serial));
        $this->git($pusher, ['-c', 'protocol.file.allow=always', 'submodule', 'add', '-q', $subRemote, 'sub']);
        $this->builder->commit($pusher, 'Add the submodule');
        $this->git($pusher, ['push', '-q', 'origin', 'HEAD:refs/heads/main']);
        $this->git($dir, ['fetch', '-q', 'origin']);
        $this->git($dir, ['merge', '-q', '--ff-only', 'origin/main']);
        $this->git($dir, ['-c', 'protocol.file.allow=always', 'submodule', 'update', '-q', '--init']);

        return $subRemote;
    }

    /** The head oid of $dir. */
    public function head(string $dir): string
    {
        return $this->builder->head($dir);
    }

    /** `rev-parse --verify <rev>` in $dir, or null when it does not resolve. */
    public function rev(string $dir, string $rev): ?string
    {
        $process = $this->process($dir, ['rev-parse', '--verify', '--quiet', $rev]);
        $process->run();

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }

    /**
     * Run plain git in $dir (fixed identity, no user or system config, no
     * hooks override: the repository's own settings apply) in a session of
     * its own (`setsid --wait`: no controlling terminal, as in a worker)
     * and return the finished process; never throws on a failure.
     *
     * The test process's own askpass and agent variables are removed
     * (Composer exports `GIT_ASKPASS=echo` to the scripts it runs, and a
     * desktop session an agent socket): a person's plain git has neither.
     *
     * @param list<string>                $args
     * @param array<string, string|false> $env
     */
    public function plainGit(string $dir, array $args, array $env = [], float $timeout = 60): Process
    {
        $process = new Process(array_merge(['setsid', '--wait', 'git'], $args), $dir, $env + self::identity() + self::WITHOUT_INHERITED + [
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_EDITOR'          => 'true',
        ]);
        $process->setTimeout($timeout);
        $process->run();

        return $process;
    }

    // ------------------------------------------------------------------
    // Refusal cases.
    // ------------------------------------------------------------------

    /**
     * A fresh remote, pusher and clone with $case's state (REFUSALS) and,
     * where the case has one, a pushed commit waiting on the remote.
     *
     * @return array{dir: string, remote: string, pusher: string, head: ?string, new: ?string, branch: string}
     */
    public function refusal(string $case): array
    {
        if (!in_array($case, self::REFUSALS, true)) {
            throw new RuntimeException("unknown refusal case {$case}");
        }
        $name = 'r'.(++$this->serial).'-'.$case;
        $remote = $this->bareRemote($name.'-remote');
        $pusher = $this->pusher($remote, $name.'-pusher');
        $branch = 'main';
        $new = null;

        switch ($case) {
            case 'diverged':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->builder->commit($dir, 'Local commit', ['local.txt' => "local\n"]);
                break;

            case 'unstaged_overlap':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['README.md' => "pushed\n"]);
                file_put_contents($dir.'/README.md', "mine, not staged\n");
                break;

            case 'staged_overlap':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['README.md' => "pushed\n"]);
                file_put_contents($dir.'/README.md', "mine, staged\n");
                $this->git($dir, ['add', 'README.md']);
                break;

            case 'untracked_in_way':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['new.txt' => "pushed\n"]);
                file_put_contents($dir.'/new.txt', "mine, untracked\n");
                break;

            case 'ignored_in_way':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['debug.log' => "pushed\n"]);
                file_put_contents($dir.'/.git/info/exclude', "debug.log\n", FILE_APPEND);
                file_put_contents($dir.'/debug.log', "mine, ignored\n");
                break;

            case 'file_where_directory':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['dir/file.txt' => "pushed\n"]);
                file_put_contents($dir.'/dir', "mine, a file where a directory is needed\n");
                break;

            case 'no_upstream':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->git($dir, ['branch', '--unset-upstream']);
                break;

            case 'no_remote':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->git($dir, ['config', '--unset', 'remote.origin.url']);
                break;

            case 'upstream_local':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->git($dir, ['branch', '-q', 'other']);
                $this->git($dir, ['branch', '-q', '--set-upstream-to=other']);
                break;

            case 'detached':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->builder->detach($dir, $this->head($dir));
                break;

            case 'unborn_with_upstream':
                $dir = $this->builder->noCommits($name);
                $this->git($dir, ['remote', 'add', 'origin', $remote]);
                $this->git($dir, ['config', 'branch.main.remote', 'origin']);
                $this->git($dir, ['config', 'branch.main.merge', 'refs/heads/main']);
                $new = $this->pushCommits($pusher);
                break;

            case 'merge_in_progress':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->conflictingSide($dir);
                $this->expectFailure($dir, ['merge', '--no-edit', 'side']);
                break;

            case 'rebase_merge':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->conflictingSide($dir);
                $this->git($dir, ['checkout', '-q', 'side']);
                $this->expectFailure($dir, ['rebase', '--merge', 'main']);
                break;

            case 'rebase_apply':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->conflictingSide($dir);
                $this->git($dir, ['checkout', '-q', 'side']);
                $this->expectFailure($dir, ['rebase', '--apply', 'main']);
                break;

            case 'cherry_pick':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->conflictingSide($dir);
                $this->expectFailure($dir, ['cherry-pick', 'side']);
                break;

            case 'revert':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $first = $this->builder->commit($dir, 'Local A', ['README.md' => "a\n"]);
                $this->builder->commit($dir, 'Local B', ['README.md' => "b\n"]);
                $this->expectFailure($dir, ['revert', '--no-edit', $first]);
                break;

            case 'bisect':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                $this->git($dir, ['bisect', 'start']);
                break;

            case 'index_lock':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher);
                file_put_contents($dir.'/.git/index.lock', '');
                break;

            case 'upstream_deleted':
                $branch = 'feature';
                $this->git($pusher, ['checkout', '-q', '-b', 'feature']);
                $this->pushCommits($pusher, 1, [], 'feature');
                $dir = $this->clone($remote, $name);
                $this->git($dir, ['checkout', '-q', '-b', 'feature', '--track', 'origin/feature']);
                $this->git($pusher, ['push', '-q', 'origin', '--delete', 'feature']);
                break;

            case 'force_pushed':
                $initial = $this->head($pusher);
                $this->pushCommits($pusher);
                $dir = $this->clone($remote, $name);
                $this->builder->resetHard($pusher, $initial);
                $k = ++$this->serial;
                $this->builder->commit($pusher, "Rewritten commit {$k}", ["rewritten-{$k}.txt" => "rewritten\n"]);
                $this->git($pusher, ['push', '-q', '--force', 'origin', 'HEAD:refs/heads/main']);
                $new = $this->head($pusher);
                break;

            case 'shallow':
                $initial = $this->head($pusher);
                $this->pushCommits($pusher);
                $dir = $this->clone($remote, $name, ['--depth', '1']);
                $this->builder->resetHard($pusher, $initial);
                $k = ++$this->serial;
                $this->builder->commit($pusher, "Beyond the shallow edge {$k}", ["beyond-{$k}.txt" => "beyond\n"]);
                $this->git($pusher, ['push', '-q', '--force', 'origin', 'HEAD:refs/heads/main']);
                $new = $this->head($pusher);
                break;

            case 'shallow_update':
                // The remote is itself shallow (one commit deep). It moves
                // to a rewritten history whose shallow edge the clone does
                // not have, so a fetch would have to add a new shallow root.
                $seed = $this->builder->repo($name.'-deep');
                $initial = $this->head($seed);
                $this->builder->commit($seed, 'Deep A', ['a.txt' => "a\n"]);
                $this->builder->commit($seed, 'Deep C', ['c.txt' => "c\n"]);
                $remote = $this->root().'/'.$name.'-shallow-remote.git';
                $this->git($this->root(), ['clone', '-q', '--bare', '--depth', '1', 'file://'.$seed, $remote]);
                $dir = $this->clone($remote, $name);
                $this->builder->resetHard($seed, $initial);
                $this->builder->commit($seed, 'Deep B', ['b.txt' => "b\n"]);
                $this->git($remote, ['fetch', '-q', '--depth', '1', 'file://'.$seed, '+refs/heads/main:refs/heads/main']);
                $pusher = $seed;
                $new = $this->head($seed);
                break;

            case 'partial_clone':
                $dir = $this->clone($remote, $name, ['--filter=blob:none']);
                $new = $this->pushCommits($pusher);
                break;

            case 'filtered_current':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['README.md' => "pushed\n"]);
                file_put_contents($dir.'/.git/info/attributes', "README.md filter=ppcurrent\n", FILE_APPEND);
                $this->git($dir, ['config', 'filter.ppcurrent.smudge', $this->bin('marker')]);
                $this->git($dir, ['config', 'filter.ppcurrent.clean', $this->bin('marker')]);
                break;

            case 'filtered_new':
                $dir = $this->clone($remote, $name);
                $new = $this->pushCommits($pusher, 1, ['.gitattributes' => "*.dat filter=ppnew\n", 'data.dat' => "data\n"]);
                $this->git($dir, ['config', 'filter.ppnew.smudge', $this->bin('marker')]);
                $this->git($dir, ['config', 'filter.ppnew.clean', $this->bin('marker')]);
                break;

            default:
                throw new RuntimeException("unhandled refusal case {$case}");
        }

        return [
            'dir'    => $dir,
            'remote' => $remote,
            'pusher' => $pusher,
            'head'   => $this->rev($dir, 'HEAD'),
            'new'    => $new,
            'branch' => $branch,
        ];
    }

    // ------------------------------------------------------------------
    // Hostile repositories.
    // ------------------------------------------------------------------

    /**
     * A fresh remote, pusher and clone with $vector (VECTORS) set with its
     * real key pointing at bin/marker, the remote it needs, and a pushed
     * commit waiting. Stand-ins it starts are stopped at cleanup().
     *
     * @return array{vector: string, dir: string, remote: string, pusher: string, head: string, new: string, url: string, standIns: array<string, HttpStandIn>, home: ?string, path: ?string}
     */
    public function hostileCase(string $vector): array
    {
        if (!isset(self::VECTORS[$vector])) {
            throw new RuntimeException("unknown vector {$vector}");
        }
        $name = 'h'.(++$this->serial).'-'.str_replace('.', '-', $vector);
        $remote = $this->bareRemote($name.'-remote');
        $pusher = $this->pusher($remote, $name.'-pusher');
        $dir = $this->clone($remote, $name);
        $head = $this->head($dir);
        $standIns = [];
        $home = null;
        $path = null;
        $marker = $this->bin('marker');
        $pushFiles = [];
        $signed = false;

        // The remote the vector needs.
        $url = $remote;
        switch (self::VECTORS[$vector]['remote']) {
            case 'http-smart':
                $standIns['remote'] = $this->track(HttpStandIn::smartHttp($remote));
                $url = $standIns['remote']->url();
                break;
            case 'http-401':
                $standIns['remote'] = $this->track(HttpStandIn::unauthorized());
                $url = $standIns['remote']->url();
                break;
            case 'ssh-dead':
                $url = 'ssh://127.0.0.1:'.StandInProcess::freePort().'/'.basename($remote);
                break;
            case 'git-dead':
                $url = 'git://127.0.0.1:'.StandInProcess::freePort().'/'.basename($remote);
                break;
        }
        $this->remoteAddress($dir, $url);

        switch ($vector) {
            case 'hook.reference-transaction':
            case 'hook.post-merge':
            case 'hook.pre-merge-commit':
            case 'hook.post-checkout':
            case 'hook.post-index-change':
                $this->hookFile($dir.'/.git/hooks', substr($vector, 5));
                break;

            case 'core.hooksPath':
                $hooks = $this->root().'/'.$name.'-hooks';
                foreach (['reference-transaction', 'post-merge', 'post-index-change', 'post-checkout'] as $hook) {
                    $this->hookFile($hooks, $hook);
                }
                $this->git($dir, ['config', 'core.hooksPath', $hooks]);
                break;

            case 'core.fsmonitor':
                $this->git($dir, ['config', 'core.fsmonitor', $marker]);
                break;

            case 'remote.uploadpack':
                $this->git($dir, ['config', 'remote.origin.uploadpack', $marker]);
                break;

            case 'core.alternateRefsCommand':
                // Alternates inside the run root: the pusher's object store.
                file_put_contents($dir.'/.git/objects/info/alternates', $pusher.'/.git/objects'."\n");
                $this->git($dir, ['config', 'core.alternateRefsCommand', $marker]);
                break;

            case 'core.sshCommand':
                $this->git($dir, ['config', 'core.sshCommand', $marker]);
                $this->git($dir, ['config', 'ssh.variant', 'ssh']);
                break;

            case 'core.gitProxy':
                $this->git($dir, ['config', 'core.gitProxy', $marker]);
                break;

            case 'credential.helper':
                $this->git($dir, ['config', 'credential.helper', $marker]);
                break;

            case 'credential.url.helper':
                $this->git($dir, ['config', 'credential.'.$standIns['remote']->base().'.helper', $marker]);
                break;

            case 'credential.include':
                $included = $this->root().'/'.$name.'-included.gitconfig';
                file_put_contents($included, "[credential]\n\thelper = ".$marker."\n");
                $this->git($dir, ['config', 'include.path', $included]);
                break;

            case 'core.askPass':
                $this->git($dir, ['config', 'core.askPass', $marker]);
                break;

            case 'url.insteadOf':
                $this->git($dir, ['config', 'protocol.ext.allow', 'always']);
                $this->git($dir, ['config', 'url.ext::'.$marker.' %S ext.insteadOf', $remote]);
                break;

            case 'remote.vcs':
                $path = $this->root().'/'.$name.'-bin';
                mkdir($path, 0700, true);
                file_put_contents($path.'/git-remote-ppevil', "#!/bin/sh\nexec ".escapeshellarg($marker)." remote-helper \"\$@\"\n");
                chmod($path.'/git-remote-ppevil', 0700);
                $this->git($dir, ['config', 'remote.origin.vcs', 'ppevil']);
                break;

            case 'filter.new-commit':
                $pushFiles = ['.gitattributes' => "*.dat filter=pphostile\n", 'data.dat' => "data\n"];
                $this->git($dir, ['config', 'filter.pphostile.smudge', $marker]);
                $this->git($dir, ['config', 'filter.pphostile.clean', $marker]);
                break;

            case 'merge.autoStash':
                $this->git($dir, ['config', 'merge.autoStash', 'true']);
                file_put_contents($dir.'/local-only.txt', "mine\n");
                $this->git($dir, ['add', 'local-only.txt']);
                break;

            case 'merge.verifySignatures':
                $this->git($dir, ['config', 'merge.verifySignatures', 'true']);
                $this->git($dir, ['config', 'gpg.program', $marker]);
                $signed = true;
                break;

            case 'diff.external':
                $this->git($dir, ['config', 'diff.external', $marker]);
                break;

            case 'core.pager':
                $this->git($dir, ['config', 'core.pager', $marker]);
                break;

            case 'submodule.recurse':
                $subRemote = $this->withSubmodule($dir, $pusher);
                $head = $this->head($dir);
                $subPusher = $this->clone($subRemote, $name.'-sub-pusher');
                $this->pushCommits($subPusher);
                $this->git($pusher, ['-c', 'protocol.file.allow=always', 'submodule', 'update', '-q', '--remote', 'sub']);
                $this->git($dir, ['config', 'submodule.recurse', 'true']);
                $this->git($dir, ['config', 'fetch.recurseSubmodules', 'true']);
                break;

            case 'gc.auto':
                $this->git($dir, ['config', 'gc.auto', '1']);
                break;

            case 'diff.textconv':
                file_put_contents($dir.'/.git/info/attributes', "* diff=pptext\n", FILE_APPEND);
                $this->git($dir, ['config', 'diff.pptext.textconv', $marker]);
                break;

            case 'diff.command':
                file_put_contents($dir.'/.git/info/attributes', "* diff=ppcmd\n", FILE_APPEND);
                $this->git($dir, ['config', 'diff.ppcmd.command', $marker]);
                break;

            case 'merge.driver':
                $pushFiles = ['.gitattributes' => "* merge=ppmerge\n", 'README.md' => "pushed\n"];
                $this->git($dir, ['config', 'merge.ppmerge.driver', $marker.' %O %A %B']);
                break;

            case 'hook.config':
                foreach (['post-merge', 'reference-transaction', 'post-index-change'] as $i => $event) {
                    $this->git($dir, ['config', "hook.pp{$i}.command", $marker.' config-hook '.$event]);
                    $this->git($dir, ['config', "hook.pp{$i}.event", $event]);
                }
                break;

            case 'replace.ref':
                // An unrelated commit (no parent) stands in for the head.
                $replacement = $this->git($dir, ['commit-tree', $head.'^{tree}', '-m', 'Replacement history']);
                $this->git($dir, ['replace', $head, $replacement]);
                break;

            case 'fetch.bundleURI':
                $standIns['bundle'] = $this->track(HttpStandIn::bundle());
                $this->git($dir, ['config', 'fetch.bundleURI', $standIns['bundle']->url('/bundle')]);
                $this->git($dir, ['config', 'transfer.bundleURI', 'true']);
                break;

            case 'fetch.bundleURI.file':
                $outside = sys_get_temp_dir().'/pp-outside-bundle-'.bin2hex(random_bytes(4)).'.bundle';
                $this->git($pusher, ['bundle', 'create', '-q', $outside, 'HEAD']);
                $this->controlFiles[] = $outside;
                $this->git($dir, ['config', 'fetch.bundleURI', 'file://'.$outside]);
                $this->git($dir, ['config', 'transfer.bundleURI', 'true']);
                break;

            case 'http.proxy':
                $standIns['proxy'] = $this->track(HttpStandIn::proxy());
                $this->git($dir, ['config', 'http.proxy', $standIns['proxy']->base()]);
                $home = $this->accountHome();
                break;

            case 'remote.proxy':
                $standIns['proxy'] = $this->track(HttpStandIn::proxy());
                $this->git($dir, ['config', 'remote.origin.proxy', $standIns['proxy']->base()]);
                $home = $this->accountHome();
                break;

            case 'http.extraHeader':
                $this->git($dir, ['config', 'http.extraHeader', self::EXTRA_HEADER.': from-the-repository']);
                break;

            case 'http.cookieFile':
                $cookies = $this->root().'/'.$name.'-cookies.txt';
                file_put_contents($cookies, "127.0.0.1\tFALSE\t/\tFALSE\t0\tppcookie\tfrom-the-repository\n");
                $this->git($dir, ['config', 'http.cookieFile', $cookies]);
                break;

            case 'http.url.sslVerify':
                $this->git($dir, ['config', 'http.'.$url.'.sslVerify', 'false']);
                break;

            case 'credential.username':
                $this->git($dir, ['config', 'credential.username', 'repository-user']);
                $home = $this->accountHome();
                break;
        }

        $new = $signed ? $this->pushSigned($pusher) : $this->pushCommits($pusher, 1, $pushFiles);

        return [
            'vector'   => $vector,
            'dir'      => $dir,
            'remote'   => $remote,
            'pusher'   => $pusher,
            'head'     => $head,
            'new'      => $new,
            'url'      => $url,
            'standIns' => $standIns,
            'home'     => $home,
            'path'     => $path,
        ];
    }

    /**
     * The control for $vector: an identical hostileCase(), then what a
     * person's plain git does with it (`git fetch origin` then
     * `git merge --ff-only @{u}`, or a `git diff` of the update, or a
     * `git log` of the head), with an account helper in a temporary home for the
     * transport vectors so a credential can travel. Reports every marker
     * line written, the stand-ins' request lines, git's own trace
     * (GIT_TRACE: every process git started) and its output, and `live`:
     * whether the vector did what it names (null where nothing here can
     * show it).
     *
     * @return array{case: array, markers: list<string>, log: array<string, list<string>>, trace: list<string>, output: string, live: ?bool}
     */
    public function hostileControl(string $vector): array
    {
        $case = $this->hostileCase($vector);
        $dir = $case['dir'];
        $markerLog = $this->root().'/control-'.(++$this->serial).'-markers.log';
        $traceLog = $this->root().'/control-'.$this->serial.'-trace.log';

        $env = [
            'PP_MARKER' => $markerLog,
            'GIT_TRACE' => $traceLog,
        ];
        if ($case['home'] !== null) {
            $env['HOME'] = $case['home'];
            $env['XDG_CONFIG_HOME'] = $case['home'].'/.config';
            $env['GIT_CONFIG_GLOBAL'] = $case['home'].'/.gitconfig';
        }
        if ($case['path'] !== null) {
            $env['PATH'] = $case['path'].':'.(string) getenv('PATH');
        }

        $output = '';
        $run = function (array $args) use ($dir, $env, &$output): Process {
            $process = $this->plainGit($dir, $args, $env);
            $output .= '$ git '.implode(' ', $args)."\n".$process->getOutput().$process->getErrorOutput();

            return $process;
        };

        $op = self::VECTORS[$vector]['op'];
        if ($op === 'rev-list') {
            $replaced = trim($run(['log', '--format=%H %s', 'HEAD'])->getOutput());
            $real = trim($this->plainGit($dir, ['--no-replace-objects', 'log', '--format=%H %s', 'HEAD'])->getOutput());
        } else {
            $run(['fetch', 'origin']);
            $run(['merge', '--ff-only', '@{u}']);
            if ($op === 'diff') {
                $run(['diff', $case['head'], $case['new']]);
            }
        }

        $markers = self::lines($markerLog);
        $trace = self::lines($traceLog);
        $log = [];
        foreach ($case['standIns'] as $role => $standIn) {
            $log[$role] = $standIn->requests();
        }

        $live = match ($vector) {
            'merge.autoStash'     => stripos($output, 'autostash') !== false,
            'submodule.recurse'   => str_contains($output, 'Fetching submodule'),
            'gc.auto'             => (bool) preg_grep('/run_command: .*\b(maintenance|gc)\b/', $trace),
            'replace.ref'         => isset($replaced, $real) && $replaced !== $real,
            'fetch.bundleURI'     => ($log['bundle'] ?? []) !== [],
            'http.proxy', 'remote.proxy' => $case['standIns']['proxy']->sawHeader('Authorization'),
            'http.extraHeader'    => $case['standIns']['remote']->sawHeader(self::EXTRA_HEADER),
            'http.cookieFile'     => $case['standIns']['remote']->sawHeader('Cookie'),
            'http.url.sslVerify', 'credential.username', 'fetch.bundleURI.file' => null,
            default               => $markers !== [],
        };

        return [
            'case'    => $case,
            'markers' => $markers,
            'log'     => $log,
            'trace'   => $trace,
            'output'  => $output,
            'live'    => $live,
        ];
    }

    /**
     * A temporary home for the account (outside any repository) whose
     * `.gitconfig` names one credential helper, by default one that answers
     * ACCOUNT_USER / ACCOUNT_SECRET.
     */
    public function accountHome(?string $helper = null): string
    {
        $home = $this->root().'/home-'.(++$this->serial);
        mkdir($home.'/.config/git', 0700, true);
        $helper ??= '!f() { echo username='.self::ACCOUNT_USER.'; echo password='.self::ACCOUNT_SECRET.'; }; f';
        file_put_contents($home.'/.gitconfig', "[credential]\n\thelper = ".self::configValue($helper)."\n");

        return $home;
    }

    // ------------------------------------------------------------------
    // Wrappers (bin/).
    // ------------------------------------------------------------------

    /** git-slow-fetch: wait $seconds before a `fetch` started in $dir. Returns the wrapper. */
    public function slowFetch(string $dir, float $seconds): string
    {
        file_put_contents($this->controlPath('git-slow-fetch', $dir), $seconds."\n");
        $this->controlFiles[] = $this->controlPath('git-slow-fetch', $dir).'.log';

        return $this->useGit('git-slow-fetch');
    }

    /** The "start/end <epoch> <pid>" lines git-slow-fetch wrote for $dir. */
    public function slowFetchLog(string $dir): array
    {
        return self::lines($this->controlPath('git-slow-fetch', $dir).'.log');
    }

    /**
     * git-timed: log the start and end of every git process started in
     * $dir (the scan's and the pull's), waiting $seconds before each of
     * $subcommands. Returns the wrapper.
     *
     * @param list<string> $subcommands
     */
    public function timed(string $dir, float $seconds, array $subcommands): string
    {
        file_put_contents($this->controlPath('git-timed', $dir), $seconds."\n".implode(' ', $subcommands)."\n");
        $this->controlFiles[] = $this->controlPath('git-timed', $dir).'.log';

        return $this->useGit('git-timed');
    }

    /**
     * The processes git-timed saw in $dir, in the order they started:
     * who (`scan` or `pull`), subcommand, start and end (epoch seconds;
     * end null while running).
     *
     * @return list<array{pid: string, who: string, sub: string, start: float, end: ?float}>
     */
    public function timedLog(string $dir): array
    {
        $processes = [];
        foreach (self::lines($this->controlPath('git-timed', $dir).'.log') as $line) {
            $parts = explode(' ', $line);
            if (($parts[0] ?? '') === 'start' && count($parts) >= 4) {
                $processes[$parts[2]] = ['pid' => $parts[2], 'who' => $parts[3], 'sub' => $parts[4] ?? '', 'start' => (float) $parts[1], 'end' => null];
            } elseif (($parts[0] ?? '') === 'end' && isset($processes[$parts[2]])) {
                $processes[$parts[2]]['end'] = (float) $parts[1];
            }
        }
        $processes = array_values($processes);
        usort($processes, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $processes;
    }

    /** git-lock-on-merge: at a `merge` in $dir, create index.lock and sleep $seconds. Returns the wrapper. */
    public function lockOnMerge(string $dir, int $seconds = 600): string
    {
        file_put_contents($this->controlPath('git-lock-on-merge', $dir), $seconds."\n");

        return $this->useGit('git-lock-on-merge');
    }

    /**
     * git-act-on: at the first call in $dir of $trigger (with an argument
     * starting with $required, when given), perform $action ('commit',
     * 'write', 'add', 'stage', 'lock', 'chmod') on $path with $value
     * ('write' and 'stage': the bytes, 'stage' then adds the path to the
     * index; 'commit': the subject; 'chmod': the mode). Returns the wrapper.
     */
    public function actOn(string $dir, string $trigger, string $action, string $path = '', string $value = '', string $required = ''): string
    {
        $control = $this->controlPath('git-act-on', $dir);
        @unlink($control.'.done');
        $bytes = in_array($action, ['write', 'stage'], true);
        $line = $bytes ? '' : $value;
        file_put_contents($control, implode("\n", [$trigger, $required, $action, $path, $line])."\n");
        if ($bytes) {
            file_put_contents($control.'.bytes', $value);
        }
        $this->controlFiles[] = $control.'.done';
        $this->controlFiles[] = $control.'.bytes';

        return $this->useGit('git-act-on');
    }

    /** Whether git-act-on performed its action in $dir. */
    public function actedOn(string $dir): bool
    {
        return is_file($this->controlPath('git-act-on', $dir).'.done');
    }

    /** git-trace2 as `project-portfolio.git_binary`; its trace for $dir is read with trace2Children(). */
    public function trace2(string $dir): string
    {
        $this->controlFiles[] = $this->logPath('git-trace2', $dir);
        @unlink($this->logPath('git-trace2', $dir));

        return $this->useGit('git-trace2');
    }

    /**
     * The argv of every process git itself started (trace2 `child_start`
     * events) under git-trace2 for processes started in $dir, in order.
     *
     * @return list<list<string>>
     */
    public function trace2Children(string $dir): array
    {
        $children = [];
        foreach (self::lines($this->logPath('git-trace2', $dir)) as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && ($event['event'] ?? '') === 'child_start') {
                $children[] = array_map('strval', (array) ($event['argv'] ?? []));
            }
        }

        return $children;
    }

    /**
     * The child argvs that are housekeeping: `gc`, `maintenance`,
     * `repack`, `prune` or `commit-graph` as the program or its subcommand.
     *
     * @param list<list<string>> $children from trace2Children()
     * @return list<string>
     */
    public static function housekeeping(array $children): array
    {
        $found = [];
        foreach ($children as $argv) {
            foreach (array_slice($argv, 0, 2) as $word) {
                if (preg_match('~(^|/|git-)(gc|maintenance|repack|prune|commit-graph)$~', $word) === 1) {
                    $found[] = implode(' ', $argv);
                    break;
                }
            }
        }

        return $found;
    }

    /** Whether git-trace2 wrote any event for processes started in $dir. */
    public function trace2Seen(string $dir): bool
    {
        return self::lines($this->logPath('git-trace2', $dir)) !== [];
    }

    /** git-assume-other-owner as `project-portfolio.git_binary`. */
    public function assumeOtherOwner(): string
    {
        return $this->useGit('git-assume-other-owner');
    }

    /** git-tty-probe as `project-portfolio.git_binary`; its log for $dir. */
    public function ttyProbe(string $dir): string
    {
        $this->controlFiles[] = $this->logPath('git-tty-probe', $dir);
        $this->probeLogsBefore ??= glob('/tmp/pp-git-tty-probe-*.log') ?: [];

        return $this->useGit('git-tty-probe');
    }

    /** @return list<string> the lines git-tty-probe wrote for processes started in $dir */
    public function ttyLog(string $dir): array
    {
        return self::lines($this->logPath('git-tty-probe', $dir));
    }

    /** timeout-logging as `project-portfolio.timeout_binary`. */
    public function timeoutLogging(string $dir): string
    {
        $wrapper = $this->bin('timeout-logging');
        $this->controlFiles[] = $this->logPath('timeout-logging', $dir);
        config(['project-portfolio.timeout_binary' => $wrapper]);

        return $wrapper;
    }

    /** @return list<string> the lines timeout-logging wrote for processes started in $dir */
    public function timeoutLog(string $dir): array
    {
        return self::lines($this->logPath('timeout-logging', $dir));
    }

    /** git-logging as `project-portfolio.git_binary`; its log for $dir is gitLoggingLog($dir). */
    public function gitLogging(string $dir): string
    {
        $this->controlFiles[] = $this->logPath('git-logging', $dir);

        return $this->useGit('git-logging');
    }

    public function gitLoggingLog(string $dir): string
    {
        return $this->logPath('git-logging', $dir);
    }

    /** The marker logs a program started in any of $dirs would write (its fallback, derived from the working directory). */
    public function markerLogs(string ...$dirs): array
    {
        $logs = [];
        foreach ($dirs as $dir) {
            $logs[] = $this->builder->markerLog($dir);
            $this->controlFiles[] = $this->builder->markerLog($dir);
        }

        return $logs;
    }

    /**
     * Every marker log bin/marker can write without PP_MARKER (it derives
     * the name from the directory it runs in, wherever that is), with a
     * hash of its content.
     *
     * @return array<string, string>
     */
    public static function markerFiles(): array
    {
        $files = [];
        foreach (glob('/tmp/pp-marker-*.log') ?: [] as $file) {
            $files[$file] = (string) @md5_file($file);
        }

        return $files;
    }

    /**
     * The marker lines written since $before, read and then removed.
     *
     * @param array<string, string> $before
     * @return list<string>
     */
    public static function newMarkers(array $before): array
    {
        $lines = [];
        foreach (self::markerFiles() as $file => $hash) {
            if (($before[$file] ?? null) === $hash) {
                continue;
            }
            $lines[] = basename($file).': '.trim((string) @file_get_contents($file));
            if (!isset($before[$file])) {
                @unlink($file);
            }
        }

        return $lines;
    }

    /** Stop every stand-in this builder started, remove every control file and the run root. */
    public function cleanup(): void
    {
        foreach ($this->standIns as $standIn) {
            $standIn->stop();
        }
        $this->standIns = [];
        foreach ($this->controlFiles as $file) {
            @unlink($file);
        }
        $this->controlFiles = [];
        // A pull reads the account's helpers with git started in a fresh
        // temporary directory; with `git-logging` or `git-trace2` as the git
        // program, or `timeout-logging` as the timeout program, that read
        // logs under a name derived from that directory. Such logs name this
        // run root (the account home lies inside it).
        foreach (array_merge(
            glob('/tmp/pp-git-logging-*.log') ?: [],
            glob('/tmp/pp-git-trace2-*.log') ?: [],
            glob('/tmp/pp-timeout-logging-*.log') ?: [],
        ) as $log) {
            if (str_contains((string) @file_get_contents($log, false, null, 0, 4096), $this->root().'/')) {
                @unlink($log);
            }
        }
        // The tty probe's lines name no path: remove the logs that appeared
        // while this builder had it in use.
        if ($this->probeLogsBefore !== null) {
            foreach (array_diff(glob('/tmp/pp-git-tty-probe-*.log') ?: [], $this->probeLogsBefore) as $log) {
                @unlink($log);
            }
            $this->probeLogsBefore = null;
        }
        $this->builder->cleanup();
    }

    // ------------------------------------------------------------------

    private function track(HttpStandIn $standIn): HttpStandIn
    {
        $this->standIns[] = $standIn;

        return $standIn;
    }

    private function useGit(string $wrapper): string
    {
        $path = $this->bin($wrapper);
        config(['project-portfolio.git_binary' => $path]);

        return $path;
    }

    /** The control file a wrapper started in $dir reads (the wrapper's own derivation). */
    private function controlPath(string $wrapper, string $dir): string
    {
        $path = '/tmp/pp-'.$wrapper.'-'.substr(hash('sha256', $dir), 0, 20).'.ctl';
        $this->controlFiles[] = $path;

        return $path;
    }

    private function logPath(string $wrapper, string $dir): string
    {
        return '/tmp/pp-'.$wrapper.'-'.substr(hash('sha256', $dir), 0, 20).'.log';
    }

    /** A hook file $hooks/$hook that runs bin/marker with the hook's name. */
    private function hookFile(string $hooks, string $hook): void
    {
        if (!is_dir($hooks)) {
            mkdir($hooks, 0700, true);
        }
        file_put_contents($hooks.'/'.$hook, "#!/bin/sh\nexec ".escapeshellarg($this->bin('marker'))." hook-{$hook} \"\$@\"\n");
        chmod($hooks.'/'.$hook, 0700);
    }

    /**
     * On a fresh branch `side`, one commit changing README.md; on `main`,
     * another commit changing it differently (so merging, rebasing or
     * cherry-picking `side` conflicts). Leaves `main` checked out.
     */
    private function conflictingSide(string $dir): void
    {
        $this->builder->branch($dir, 'side');
        $this->builder->checkout($dir, 'side');
        $this->builder->commit($dir, 'Side change', ['README.md' => "side\n"]);
        $this->builder->checkout($dir, 'main');
        $this->builder->commit($dir, 'Main change', ['README.md' => "main\n"]);
    }

    /**
     * A commit carrying a (fake) PGP signature header on $pusher's `main`,
     * pushed: merging it with `merge.verifySignatures` asks gpg.program.
     */
    private function pushSigned(string $pusher): string
    {
        $k = ++$this->serial;
        $this->builder->commit($pusher, "Signed commit {$k}", ["signed-{$k}.txt" => "signed\n"]);
        $raw = $this->git($pusher, ['cat-file', 'commit', 'HEAD'], trim: false);
        $signature = "gpgsig -----BEGIN PGP SIGNATURE-----\n \n iQEzBAABCAAdFiEEstandinstandinstandinstandin\n =abcd\n -----END PGP SIGNATURE-----\n";
        $lines = explode("\n", $raw);
        $out = [];
        $inserted = false;
        foreach ($lines as $line) {
            $out[] = $line;
            if (!$inserted && str_starts_with($line, 'committer ')) {
                $out[] = rtrim($signature, "\n");
                $inserted = true;
            }
        }
        $process = $this->process($pusher, ['hash-object', '-t', 'commit', '-w', '--stdin']);
        $process->setInput(implode("\n", $out));
        $process->mustRun();
        $oid = trim($process->getOutput());
        $this->git($pusher, ['update-ref', 'refs/heads/main', $oid]);
        $this->git($pusher, ['push', '-q', 'origin', 'HEAD:refs/heads/main']);

        return $oid;
    }

    /** Run git expecting it to fail (a conflict); fails when it succeeds. */
    private function expectFailure(string $dir, array $args): void
    {
        $process = $this->process($dir, $args);
        $process->run();
        if ($process->isSuccessful()) {
            throw new RuntimeException('expected git '.implode(' ', $args).' to stop with a conflict');
        }
    }

    /** @return array<string, string> */
    private static function identity(): array
    {
        return [
            'GIT_AUTHOR_NAME'     => 'Fixture Author',
            'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
            'GIT_COMMITTER_NAME'  => 'Fixture Author',
            'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
            'GIT_AUTHOR_DATE'     => '2026-03-01T00:00:00Z',
            'GIT_COMMITTER_DATE'  => '2026-03-01T00:00:00Z',
        ];
    }

    /** A config value written by hand: quoted, with `"` and `\` escaped. */
    private static function configValue(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /** @return list<string> the non-empty lines of $file ([] when absent) */
    private static function lines(string $file): array
    {
        return array_values(array_filter(
            explode("\n", (string) @file_get_contents($file)),
            static fn (string $line): bool => $line !== '',
        ));
    }

    /** Run git in $dir with every program it could start turned off; its output. */
    private function git(string $dir, array $args, bool $trim = true): string
    {
        $process = $this->process($dir, $args);
        $process->mustRun();

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }

    private function process(string $dir, array $args): Process
    {
        $process = new Process(
            array_merge([
                'git',
                '-c', 'core.hooksPath=/dev/null',
                '-c', 'core.fsmonitor=false',
                '-c', 'core.pager=cat',
                '-c', 'diff.external=',
                '-c', 'gc.auto=0',
                '-c', 'maintenance.auto=false',
                '-c', 'commit.gpgSign=false',
                '-c', 'merge.verifySignatures=false',
                '-c', 'submodule.recurse=false',
            ], $args),
            $dir,
            self::identity() + self::WITHOUT_INHERITED + [
                'GIT_CONFIG_GLOBAL'   => '/dev/null',
                'GIT_CONFIG_NOSYSTEM' => '1',
                'GIT_TERMINAL_PROMPT' => '0',
                'GIT_EDITOR'          => 'true',
            ],
        );
        $process->setTimeout(120);

        return $process;
    }
}
