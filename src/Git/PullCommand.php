<?php

namespace ClarionApp\ProjectPortfolio\Git;

/**
 * One allowlisted git call of a pull. Named constructors only, for exactly
 * the calls a pull makes: the detection and the alternates, the program-key
 * audit and the filter-driver enumeration, the branch, head and upstream
 * reads, the effective remote address, the fetch, the post-fetch reads
 * (tracking ref, ahead/behind, ancestry), the read-only checks (changed
 * paths, status, attributes now and in the fetched commit), the merge, and
 * the consistency check's changed-path list. The account helper read is a
 * shape too, run by `AccountCredentials` outside any repository.
 *
 * Every ref name, remote name and object id is validated when the command
 * is built (`GitFailure::unsafeCommand()`), so a bad value never reaches a
 * process. `raw()` exists only as the refusal probe: `PullRunner::run()`
 * refuses it before a process starts.
 */
final class PullCommand
{
    /**
     * The program-key audit: keys that select a remote helper, a partial
     * clone, a bundle address, transport or credential settings, or
     * config-defined hooks. Canonical keys have a lower-case section and
     * name, so the expression is written in lower case. The helper keys
     * (`credential.helper`, `credential.<url>.helper`) also match here and
     * are let through by `auditFindings()`.
     */
    public const AUDIT_REGEXP = '^(remote\..*\.(vcs|promisor|proxy|proxyauthmethod)|extensions\.partialclone|fetch\.bundleuri|transfer\.bundleuri|http\..*|credential\..*|hook\..*)$';

    /** The account's credential helper keys (canonical form). */
    public const HELPER_KEY_PATTERN = '/^credential\.(.+\.)?helper\z/s';

    /** The format of the upstream read: upstream ref, remote name, remote ref. */
    public const UPSTREAM_FORMAT = '%(upstream)%00%(upstream:remotename)%00%(upstream:remoteref)';

    private const REMOTE_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}\z/';

    private const OID_PATTERN = '/^(?:[0-9a-f]{40}|[0-9a-f]{64})\z/';

    private const REF_MAX_BYTES = 255;

    /** Kinds whose process may write to the repository; every other kind takes no optional locks. */
    private const WRITING = ['fetch', 'merge'];

    /** Every named kind and the subcommand it must have. */
    private const KINDS = [
        'detect'           => 'rev-parse',
        'count-objects'    => 'count-objects',
        'audit'            => 'config',
        'filter-drivers'   => 'config',
        'account-helpers'  => 'config',
        'symbolic-ref'     => 'symbolic-ref',
        'head-commit'      => 'rev-parse',
        'upstream'         => 'for-each-ref',
        'remote-url'       => 'config',
        'get-url'          => 'ls-remote',
        'fetch'            => 'fetch',
        'verify-commit'    => 'rev-parse',
        'ahead-behind'     => 'rev-list',
        'is-ancestor'      => 'merge-base',
        'changed-paths'    => 'diff',
        'changed-names'    => 'diff',
        'status'           => 'status',
        'check-attr'       => 'check-attr',
        'merge'            => 'merge',
    ];

    /**
     * @param list<string> $args
     * @param list<string> $overrides extra `-c` values this call needs (the fetch's followRemoteHEAD)
     */
    private function __construct(
        private string $kind,
        private string $subcommand,
        private array $args,
        private array $overrides = [],
        private string $input = '',
    ) {
    }

    /** `rev-parse --path-format=absolute --show-toplevel --git-dir --git-common-dir` (run without `--git-dir`). */
    public static function detect(): self
    {
        return new self('detect', 'rev-parse', ['--path-format=absolute', '--show-toplevel', '--git-dir', '--git-common-dir']);
    }

    /** `count-objects -v` (only its `alternate:` lines are read). */
    public static function countObjects(): self
    {
        return new self('count-objects', 'count-objects', ['-v']);
    }

    /** The program-key audit (exit 1 = no such key). */
    public static function audit(): self
    {
        return new self('audit', 'config', ['--includes', '--name-only', '--get-regexp', self::AUDIT_REGEXP]);
    }

    /** `config --includes --name-only --get-regexp ^filter\.` (exit 1 = none). */
    public static function filterDrivers(): self
    {
        return new self('filter-drivers', 'config', ['--includes', '--name-only', '--get-regexp', '^filter\.']);
    }

    /** The account's helper entries of one of its global files (exit 1 = none). */
    public static function accountHelpers(string $file): self
    {
        if ($file === '' || ! str_starts_with($file, '/') || preg_match('/[\x00-\x1F\x7F]/', $file) === 1) {
            throw GitFailure::unsafeCommand();
        }

        return new self('account-helpers', 'config', ['--file', $file, '--includes', '-z', '--get-regexp', '^credential\..*helper$']);
    }

    /** `symbolic-ref -q HEAD` (exit 1: detached). */
    public static function symbolicRef(): self
    {
        return new self('symbolic-ref', 'symbolic-ref', ['-q', 'HEAD']);
    }

    /** `rev-parse --verify --quiet HEAD^{commit}` (exit 1: unborn). */
    public static function headCommit(): self
    {
        return new self('head-commit', 'rev-parse', ['--verify', '--quiet', 'HEAD^{commit}']);
    }

    /** The upstream of a local branch: `for-each-ref --format=… refs/heads/<b>`. */
    public static function upstream(string $branchRef): self
    {
        self::assertRef($branchRef, 'refs/heads/');

        return new self('upstream', 'for-each-ref', ['--format='.self::UPSTREAM_FORMAT, $branchRef]);
    }

    /** `config --get remote.<r>.url` (exit 1: no such remote). */
    public static function remoteUrl(string $remote): self
    {
        self::assertRemote($remote);

        return new self('remote-url', 'config', ['--get', 'remote.'.$remote.'.url']);
    }

    /** `ls-remote --get-url <remote>`: the effective address, rewrites applied, nothing contacted. */
    public static function getUrl(string $remote): self
    {
        self::assertRemote($remote);

        return new self('get-url', 'ls-remote', ['--get-url', $remote]);
    }

    /**
     * The fetch of one remote branch into its tracking ref, by remote name.
     *
     * `--porcelain --verbose` prints one line for the tracking ref on
     * standard output (flag, old oid, new oid, ref), `=` when it did not
     * move; git prints none for a ref it rejected (a fetch into a shallow
     * clone that would need new shallow roots exits 0 that way). `--quiet`
     * would suppress those lines, so it is not used; `--porcelain` also
     * drops the human-readable "From <address>" header.
     */
    public static function fetch(string $remote, string $remoteRef, string $trackingRef): self
    {
        self::assertRemote($remote);
        self::assertRef($remoteRef, 'refs/heads/');
        self::assertRef($trackingRef, 'refs/remotes/');

        return new self('fetch', 'fetch', [
            '--porcelain', '--verbose', '--no-tags', '--refmap=', '--no-prune', '--no-prune-tags',
            '--no-recurse-submodules', '--no-write-fetch-head', '--no-auto-gc', '--no-auto-maintenance',
            '--no-write-commit-graph', '--upload-pack=git-upload-pack',
            $remote, '+'.$remoteRef.':'.$trackingRef,
        ], ['remote.'.$remote.'.followRemoteHEAD=never']);
    }

    /** `rev-parse --verify --quiet <trackingRef>^{commit}`: the fetched commit. */
    public static function verifyCommit(string $trackingRef): self
    {
        self::assertRef($trackingRef, 'refs/remotes/');

        return new self('verify-commit', 'rev-parse', ['--verify', '--quiet', $trackingRef.'^{commit}']);
    }

    /** `rev-list --left-right --count <head>...<new>`. */
    public static function aheadBehind(string $head, string $new): self
    {
        self::assertOid($head);
        self::assertOid($new);

        return new self('ahead-behind', 'rev-list', ['--left-right', '--count', $head.'...'.$new]);
    }

    /** `merge-base --is-ancestor <head> <new>` (exit 1: not an ancestor). */
    public static function isAncestor(string $head, string $new): self
    {
        self::assertOid($head);
        self::assertOid($new);

        return new self('is-ancestor', 'merge-base', ['--is-ancestor', $head, $new]);
    }

    /** `diff --name-status --no-renames -z --no-ext-diff --no-textconv <head> <new>`: the paths the update changes. */
    public static function changedPaths(string $head, string $new): self
    {
        self::assertOid($head);
        self::assertOid($new);

        return new self('changed-paths', 'diff', ['--name-status', '--no-renames', '-z', '--no-ext-diff', '--no-textconv', $head, $new]);
    }

    /** `diff --name-only --no-renames -z --no-ext-diff --no-textconv <from> <to>`: the consistency check's paths. */
    public static function changedNames(string $from, string $to): self
    {
        self::assertOid($from);
        self::assertOid($to);

        return new self('changed-names', 'diff', ['--name-only', '--no-renames', '-z', '--no-ext-diff', '--no-textconv', $from, $to]);
    }

    /**
     * `status --porcelain=v2 -z --untracked-files=no --ignore-submodules=all
     * --no-renames`: the staged and unstaged changes of tracked files, read
     * before the update (changes in its way) and by the consistency check
     * (each update path matches the current head in the index and on disk).
     */
    public static function status(): self
    {
        return new self('status', 'status', ['--porcelain=v2', '-z', '--untracked-files=no', '--ignore-submodules=all', '--no-renames']);
    }

    /**
     * `check-attr [--source=<new>] -z --stdin filter` over $paths (given on
     * standard input, NUL-separated): the filter attribute of each path in
     * the current attributes, or in those of the fetched commit.
     *
     * @param list<string> $paths
     */
    public static function checkAttr(array $paths, ?string $source = null): self
    {
        foreach ($paths as $path) {
            if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
                throw GitFailure::unsafeCommand();
            }
        }
        $args = [];
        if ($source !== null) {
            self::assertOid($source);
            $args[] = '--source='.$source;
        }
        $args = array_merge($args, ['-z', '--stdin', 'filter']);
        $input = $paths === [] ? '' : implode("\0", $paths)."\0";

        return new self('check-attr', 'check-attr', $args, [], $input);
    }

    /** The fast-forward to a fetched, validated commit. */
    public static function merge(string $oid): self
    {
        self::assertOid($oid);

        return new self('merge', 'merge', [
            '--ff-only', '--no-verify', '--no-edit', '--no-stat', '--no-log', '--no-autostash',
            '--no-verify-signatures', '--no-overwrite-ignore', '--quiet', $oid,
        ]);
    }

    /** The allowlist probe seam: an arbitrary subcommand the runner must refuse. */
    public static function raw(string $subcommand, array $args = []): self
    {
        return new self('raw', $subcommand, array_values(array_map('strval', $args)));
    }

    // ------------------------------------------------------------------

    public function kind(): string
    {
        return $this->kind;
    }

    public function subcommand(): string
    {
        return $this->subcommand;
    }

    /** @return list<string> */
    public function args(): array
    {
        return $this->args;
    }

    /** @return list<string> the `-c` values this call adds to the common ones */
    public function overrides(): array
    {
        return $this->overrides;
    }

    /** The standard input of the process ('' for every shape but `check-attr`). */
    public function input(): string
    {
        return $this->input;
    }

    /** True for a shape a named constructor built (never `raw()`). */
    public function isAllowlisted(): bool
    {
        return (self::KINDS[$this->kind] ?? null) === $this->subcommand;
    }

    public function writes(): bool
    {
        return in_array($this->kind, self::WRITING, true);
    }

    /**
     * Whether the runner's `-c` values are given to this call. Not to the
     * program-key audit: it must list the repository's own settings only,
     * and those values name `http.*` and `transfer.*` keys themselves
     * (`git config` starts no program, so nothing is left unneutralised).
     */
    public function carriesOverrides(): bool
    {
        return $this->kind !== 'audit';
    }

    /**
     * The detection runs before the repository is known, and the account
     * helper read outside any repository: no `--git-dir`/`--work-tree`.
     */
    public function needsRepository(): bool
    {
        return $this->kind !== 'detect' && $this->kind !== 'account-helpers';
    }

    /**
     * The audit's findings: every key it listed except the credential
     * helper keys (those are emptied and replaced by the account's own).
     *
     * @return list<string>
     */
    public static function auditFindings(string $output): array
    {
        $found = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $key) {
            $key = trim($key);
            if ($key === '' || preg_match(self::HELPER_KEY_PATTERN, strtolower($key)) === 1) {
                continue;
            }
            $found[] = $key;
        }

        return $found;
    }

    // ------------------------------------------------------------------

    private static function assertRemote(string $remote): void
    {
        if (preg_match(self::REMOTE_NAME_PATTERN, $remote) !== 1 || str_contains($remote, '..')) {
            throw GitFailure::unsafeCommand();
        }
    }

    private static function assertOid(string $oid): void
    {
        if (preg_match(self::OID_PATTERN, $oid) !== 1) {
            throw GitFailure::unsafeCommand();
        }
    }

    /**
     * A full ref name under $prefix: at most 255 bytes, something after the
     * prefix, no `..`, `//`, `@{`, control character, space or any of
     * `~^:?*[\`, no leading `-`, no trailing `/`, `.` or `.lock`.
     */
    private static function assertRef(string $ref, string $prefix): void
    {
        if ($ref === ''
            || strlen($ref) > self::REF_MAX_BYTES
            || ! str_starts_with($ref, $prefix)
            || strlen($ref) === strlen($prefix)
            || str_starts_with($ref, '-')
            || str_contains($ref, '..')
            || str_contains($ref, '//')
            || str_contains($ref, '@{')
            || str_contains($ref, '/.')
            || preg_match('/[\x00-\x20\x7F~^:?*\[\\\\]/', $ref) === 1
            || str_ends_with($ref, '/')
            || str_ends_with($ref, '.')
            || str_ends_with($ref, '.lock')
        ) {
            throw GitFailure::unsafeCommand();
        }
    }
}
