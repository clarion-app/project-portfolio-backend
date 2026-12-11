<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Git\AccountCredentials;
use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\PullCommand;
use ClarionApp\ProjectPortfolio\Git\PullRunner;
use ClarionApp\ProjectPortfolio\Git\RemoteAddress;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;
use ClarionApp\ProjectPortfolio\Scan\ProjectGates;

/**
 * One pull of one claimed project: the path gate, the repository checks,
 * the fetch of the branch's upstream into its one tracking ref, the
 * read-only checks that decide every refusal before anything is written
 * to the work tree, and the fast-forward to the fetched, validated commit.
 *
 * Every process runs through `PullRunner` before the deadline (the
 * attempt's start + `pull_seconds`). Nothing here writes the database
 * except `PullResultWriter::markUpdating()` just before the update. An
 * update that did not end `pulled` skips `Consistency` only when git wrote
 * nothing (another program's lock; git's refusal before it wrote
 * anything); every other end asks `Consistency` first, and only a
 * consistent repository at the old head is classified by git's text.
 *
 * The job resolves it from the container (constructor parameters by name).
 */
class Puller
{
    public const CHECKING = 'checking';

    public const UPDATING = 'updating';

    /** Files in the git dir that mean an operation is in progress, and its name. */
    private const OPERATIONS = [
        'rebase-merge'     => 'rebase',
        'rebase-apply'     => 'rebase',
        'MERGE_HEAD'       => 'merge',
        'CHERRY_PICK_HEAD' => 'cherry-pick',
        'REVERT_HEAD'      => 'revert',
        'BISECT_LOG'       => 'bisect',
    ];

    /** git's own refusals before it writes anything (it checks every path first). */
    private const PRE_WRITE_REFUSALS = [
        'would be overwritten by merge',
        'untracked working tree files would be overwritten',
    ];

    private string $path;

    private PullRunner $runner;

    /** @var list<array{0: string, 1: string}> */
    private array $helpers;

    private string $phase = self::CHECKING;

    private ?GitRepository $repo = null;

    private ?PullOutcome $opened = null;

    private bool $openTried = false;

    /** @var list<string>|null */
    private ?array $overrides = null;

    private bool $fetching = false;

    private ?string $remoteKey = null;

    /** The outcome base after a successful fetch (fetch figures known). */
    private ?PullOutcome $fetched = null;

    private ?string $from = null;

    private ?string $to = null;

    private int $behind = 0;

    public function __construct(
        private string $nodeId,
        private string $projectId,
        private string $attemptId,
        private ProjectLocation $row,
    ) {
        $this->path = (string) $row->path;
        $this->helpers = AccountCredentials::helpers(PullSettings::home());
        $this->runner = new PullRunner(microtime(true) + PullSettings::pullSeconds(), $this->helpers);
    }

    /** `checking` until the update is about to start, then `updating`. */
    public function phase(): string
    {
        return $this->phase;
    }

    /**
     * The check of an interrupted pull (no fetch): null when the repository
     * is consistent again (the pull goes on), else `interrupted` once more.
     */
    public function checkInterrupted(): ?PullOutcome
    {
        $from = $this->row->pull_update_from;
        $to = $this->row->pull_update_to;
        $still = PullOutcome::interrupted($from, $to, branchMoved: false);

        try {
            if ($this->open() !== null || $this->repo === null) {
                return $still;
            }
        } catch (\Throwable) {
            return $still;
        }

        $verdict = Consistency::check($this->path, $this->repo, $from, $to, $this->helpers);

        return $verdict['consistent'] ? null : $still;
    }

    /** The whole pull. Throws only after the update began (the caller asks `Consistency`). */
    public function pull(): PullOutcome
    {
        try {
            return $this->steps();
        } catch (GitFailure $e) {
            if ($this->phase === self::UPDATING) {
                throw $e;
            }

            $code = match ($e->code()) {
                'git_missing'       => 'git_missing',
                'git_unsafe_config' => 'unsafe_config',
                'git_timeout'       => $this->fetching ? 'remote_timeout' : 'pull_failed',
                default             => 'pull_failed',
            };

            return $this->fetched?->withCode($code) ?? PullOutcome::of($code, [], $this->remoteKey);
        }
    }

    /**
     * After a failure once the update began (the row's phase is
     * `updating`, from and to as the row records them): what `Consistency`
     * finds decides (`pulled`, `update_failed`, `changed_meanwhile`, or
     * `interrupted`; `interrupted` too when the repository cannot be
     * opened to ask).
     */
    public function afterFailure(?string $from, ?string $to): PullOutcome
    {
        $this->from ??= $from;
        $this->to ??= $to;
        if ($this->repo === null) {
            try {
                $this->open();
            } catch (\Throwable) {
                // Not opened: afterUpdate() reports interrupted.
            }
        }

        return $this->afterUpdate('');
    }

    // ------------------------------------------------------------------

    private function steps(): PullOutcome
    {
        // 1-2. The path gate and the repository.
        $refused = $this->open();
        if ($refused !== null) {
            return $refused;
        }
        $repo = $this->repo;

        // 3. Write access to everything a pull writes.
        if (! $this->writable($repo)) {
            return PullOutcome::of('not_writable');
        }

        // 4. An operation in progress, or another program's lock.
        foreach (self::OPERATIONS as $file => $op) {
            if (file_exists($repo->gitDir.'/'.$file) || file_exists($repo->commonDir.'/'.$file)) {
                return PullOutcome::of('operation_in_progress', ['op' => $op]);
            }
        }
        foreach (['index.lock', 'HEAD.lock'] as $lock) {
            if (file_exists($repo->gitDir.'/'.$lock)) {
                return PullOutcome::of('busy');
            }
        }

        // 5. The repository's own settings that name a remote helper, a
        // partial clone, a bundle address, transport or credential settings.
        $audit = $this->git(PullCommand::audit());
        if ($audit['exit'] === 0 && PullCommand::auditFindings($audit['output']) !== []) {
            return PullOutcome::of('unsafe_config');
        }
        if ($audit['exit'] !== 0 && $audit['exit'] !== 1) {
            return PullOutcome::of('pull_failed');
        }

        // 6. The branch and its head.
        $symbolic = $this->git(PullCommand::symbolicRef());
        if ($symbolic['exit'] === 1) {
            return PullOutcome::of('detached');
        }
        if ($symbolic['exit'] !== 0) {
            return PullOutcome::of('pull_failed');
        }
        $branchRef = trim($symbolic['output']);

        $head = $this->currentHead($this->runner);
        if ($head === null) {
            return PullOutcome::of('unborn');
        }

        // 7. The upstream, and its remote.
        try {
            $upstreamCommand = PullCommand::upstream($branchRef);
        } catch (GitFailure) {
            return PullOutcome::of('no_upstream');
        }
        $upstream = $this->git($upstreamCommand);
        if ($upstream['exit'] !== 0) {
            return PullOutcome::of('pull_failed');
        }
        [$trackingRef, $remote, $remoteRef] = array_pad(explode("\0", rtrim($upstream['output'], "\n")), 3, '');
        if ($trackingRef === '') {
            return PullOutcome::of('no_upstream');
        }
        if ($remote === '.' || $remote === '') {
            return PullOutcome::of('no_remote');
        }
        try {
            $urlCommand = PullCommand::remoteUrl($remote);
            $fetchCommand = PullCommand::fetch($remote, $remoteRef, $trackingRef);
            PullCommand::verifyCommit($trackingRef);
        } catch (GitFailure) {
            return PullOutcome::of('no_upstream');
        }
        $url = $this->git($urlCommand);
        if ($url['exit'] === 1) {
            return PullOutcome::of('no_remote');
        }
        if ($url['exit'] !== 0) {
            return PullOutcome::of('pull_failed');
        }

        // 8. The effective address (git's own rewrites applied).
        $effective = $this->git(PullCommand::getUrl($remote));
        $address = trim($effective['output']);
        if ($effective['exit'] !== 0 || $address === '') {
            return PullOutcome::of('unsupported_remote');
        }
        $kind = RemoteAddress::classify($address);
        $this->remoteKey = RemoteAddress::remoteKey($remote, $address);
        if ($kind === null) {
            return PullOutcome::of('unsupported_remote', [], $this->remoteKey);
        }
        if (RemoteAddress::usesSsh($kind) && ! PullRunner::sshAvailable()) {
            return PullOutcome::of('git_missing', [], $this->remoteKey);
        }

        // 9. The fetch.
        $this->fetching = true;
        $fetch = $this->git($fetchCommand);
        $this->fetching = false;
        if ($fetch['timed_out']) {
            return PullOutcome::of('remote_timeout', [], $this->remoteKey);
        }
        if ($fetch['exit'] !== 0) {
            return PullOutcome::of(...$this->fetchFailure($fetch['error'], $repo, $trackingRef));
        }
        if (self::shallowRejected($fetch['error'])) {
            return PullOutcome::of('shallow', [], $this->remoteKey);
        }
        $line = self::porcelainLine($fetch['output'], $trackingRef);
        if ($line === null || $line['flag'] === '!') {
            return is_file($repo->commonDir.'/shallow')
                ? PullOutcome::of('shallow', [], $this->remoteKey)
                : PullOutcome::of('fetch_failed', ['git' => GitText::sanitise($fetch['error'])], $this->remoteKey);
        }
        $trackingMoved = $line['old'] !== $line['new'];

        // 10. The fetched commit and how the branch relates to it.
        $verify = $this->git(PullCommand::verifyCommit($trackingRef));
        $new = trim($verify['output']);
        if ($verify['exit'] !== 0 || preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $new) !== 1) {
            return PullOutcome::of('fetch_failed', ['git' => ''], $this->remoteKey);
        }
        $counts = $this->git(PullCommand::aheadBehind($head, $new));
        if ($counts['exit'] !== 0 || preg_match('/^(\d+)\s+(\d+)\s*$/', $counts['output'], $m) !== 1) {
            return PullOutcome::of('pull_failed', [], $this->remoteKey);
        }
        $ahead = (int) $m[1];
        $behind = (int) $m[2];
        $this->behind = $behind;
        $this->fetched = PullOutcome::afterFetch('up_to_date', [], $ahead, $behind, $this->remoteKey, $trackingMoved);

        if ($behind === 0) {
            return $ahead > 0
                ? $this->fetched->withCode('ahead', ['m' => $ahead])
                : $this->fetched->withCode('up_to_date');
        }
        if ($ahead > 0) {
            return $this->diverged($repo, $ahead, $behind);
        }
        $ancestor = $this->git(PullCommand::isAncestor($head, $new));
        if ($ancestor['exit'] === 1) {
            return $this->diverged($repo, $ahead, $behind);
        }
        if ($ancestor['exit'] !== 0) {
            return $this->fetched->withCode('pull_failed');
        }

        // 11. The read-only checks.
        $refusal = $this->readOnlyChecks($repo, $head, $new);
        if ($refusal !== null) {
            return $refusal;
        }

        [$gate] = PullGates::check($this->nodeId, $this->projectId, $this->attemptId);
        if ($gate === PullGates::RELEASE) {
            return PullOutcome::released();
        }
        if ($gate !== PullGates::OK) {
            return $this->fetched->withCode('stopped');
        }

        // 12. The update is about to start; the branch and head must still
        // be exactly the ones checked.
        if (! PullResultWriter::markUpdating($this->nodeId, $this->projectId, $this->attemptId, $head, $new)) {
            return $this->fetched->withCode('stopped');
        }
        $this->phase = self::UPDATING;
        $this->from = $head;
        $this->to = $new;

        $again = $this->git(PullCommand::symbolicRef());
        if ($again['exit'] !== 0 || trim($again['output']) !== $branchRef || $this->currentHead($this->runner) !== $head) {
            return $this->fetched->withCode('changed_meanwhile', [], null, true);
        }

        // 13. The fast-forward.
        $merge = $this->git(PullCommand::merge($new), $this->filterOverrides($repo));
        if (! $merge['timed_out'] && $merge['exit'] === 0
            && $this->headAfterUpdate() === $new) {
            return $this->fetched->withCode('pulled', ['n' => $behind], $behind, true);
        }

        // Only two ends skip the consistency check, both with nothing
        // written: another program held the index lock (git takes it before
        // it writes anything; a branch ref's lock fails only after the work
        // tree was written), or git refused before it wrote anything (it
        // checks every path first).
        $text = $merge['error']."\n".$merge['output'];
        if (! $merge['timed_out'] && $merge['exit'] !== 0) {
            $now = $this->headAfterUpdate();
            if ($now === $head && preg_match("/Unable to create '[^']*index\\.lock': File exists/", $text) === 1) {
                return $this->fetched->withCode('busy');
            }
            if ($now === $head && ! Consistency::lockLeft($repo) && self::refusedBeforeWriting($text)) {
                return $this->fetched->withCode('update_failed', ['git' => GitText::sanitise($merge['error'])]);
            }
        }

        return $this->afterUpdate($merge['timed_out'] ? '' : $text, $merge['error']);
    }

    /**
     * Steps 1-2: the path gate (shared with the scan) and the repository's
     * detection with the pull's own profile (no `safe.directory`: git's
     * ownership check stands). Null when both pass; then $this->repo is set.
     */
    private function open(): ?PullOutcome
    {
        if ($this->openTried) {
            return $this->opened;
        }
        $this->openTried = true;

        $gate = ProjectGates::pathGate($this->row);
        if ($gate !== null) {
            return $this->opened = PullOutcome::of($gate->isMissing() ? 'directory_missing' : (string) $gate->code);
        }

        $detect = $this->runner->run(PullCommand::detect(), $this->path, null);
        if ($detect['exit'] !== 0) {
            return $this->opened = PullOutcome::of(
                str_contains($detect['error'], 'detected dubious ownership') ? 'other_owner' : 'stopped'
            );
        }

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $detect['output'])),
            static fn (string $line): bool => $line !== '',
        ));
        if (count($lines) < 3 || realpath($lines[0]) !== realpath($this->path)) {
            return $this->opened = PullOutcome::of('stopped');
        }
        [, $gitDir, $commonDir] = $lines;
        $roots = AllowedRoots::resolved();
        $realGitDir = realpath($gitDir);
        $realCommonDir = realpath($commonDir);
        if ($realGitDir === false || ! AllowedRoots::contains($realGitDir, $roots)
            || $realCommonDir === false || ! AllowedRoots::contains($realCommonDir, $roots)
        ) {
            return $this->opened = PullOutcome::of('git_outside_allowed');
        }

        $repo = new GitRepository($this->path, $gitDir, $commonDir);
        $objects = $this->runner->run(PullCommand::countObjects(), $this->path, $repo);
        if ($objects['exit'] !== 0) {
            return $this->opened = PullOutcome::of('pull_failed');
        }
        foreach (explode("\n", $objects['output']) as $line) {
            $line = trim($line);
            if (! str_starts_with($line, 'alternate:')) {
                continue;
            }
            $alternate = realpath(trim(substr($line, strlen('alternate:'))));
            if ($alternate === false || ! AllowedRoots::contains($alternate, $roots)) {
                return $this->opened = PullOutcome::of('git_outside_allowed');
            }
        }

        $this->repo = $repo;

        return $this->opened = null;
    }

    /**
     * Every place a pull writes, checked for the worker's effective
     * account: the work tree, the git and common dirs, `objects` and each
     * of its subdirectories, `refs`, `refs/heads`, `logs` and
     * `logs/refs/heads`, and the files `index`, `HEAD` and `packed-refs`.
     * What does not exist yet is not checked (git creates it).
     */
    private function writable(GitRepository $repo): bool
    {
        $common = $repo->commonDir;
        $paths = [$this->path, $repo->gitDir, $common];
        foreach (['objects', 'refs', 'refs/heads', 'logs', 'logs/refs/heads'] as $dir) {
            if (is_dir($common.'/'.$dir)) {
                $paths[] = $common.'/'.$dir;
            }
        }
        $objects = $common.'/objects';
        if (is_dir($objects)) {
            foreach (scandir($objects) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($objects.'/'.$entry) && ! is_link($objects.'/'.$entry)) {
                    $paths[] = $objects.'/'.$entry;
                }
            }
        }
        foreach ([$repo->gitDir.'/index', $repo->gitDir.'/HEAD', $common.'/packed-refs'] as $file) {
            if (file_exists($file)) {
                $paths[] = $file;
            }
        }

        foreach ($paths as $path) {
            if (! is_writable($path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Step 11: the paths the update changes, then (in order) an
     * uncommitted change on one of them, a local file where the update
     * creates a file or needs a directory, and a content filter in the
     * current attributes or in those of the fetched commit. Null when none
     * applies.
     */
    private function readOnlyChecks(GitRepository $repo, string $head, string $new): ?PullOutcome
    {
        $diff = $this->git(PullCommand::changedPaths($head, $new));
        if ($diff['exit'] !== 0) {
            return $this->fetched->withCode('pull_failed');
        }
        $tokens = explode("\0", $diff['output']);
        $changed = [];
        $added = [];
        $deleted = [];
        for ($i = 0; $i + 1 < count($tokens); $i += 2) {
            $status = $tokens[$i];
            $file = $tokens[$i + 1];
            if ($status === '' || $file === '') {
                continue;
            }
            $changed[] = $file;
            if ($status[0] === 'A') {
                $added[] = $file;
            } elseif ($status[0] === 'D') {
                $deleted[$file] = true;
            }
        }
        if ($changed === []) {
            return null;
        }

        $overrides = $this->filterOverrides($repo);

        $status = $this->git(PullCommand::status(), $overrides);
        if ($status['exit'] !== 0) {
            return $this->fetched->withCode('pull_failed');
        }
        $dirty = array_flip(StatusEntries::paths($status['output']));
        $inWay = array_values(array_filter($changed, static fn (string $file): bool => isset($dirty[$file])));
        if ($inWay !== []) {
            return $this->fetched->withCode('uncommitted_in_way', ['names' => $inWay]);
        }

        $blocking = [];
        foreach ($added as $file) {
            $parts = explode('/', $file);
            $prefix = '';
            foreach ($parts as $k => $part) {
                $prefix = $prefix === '' ? $part : $prefix.'/'.$part;
                $last = $k === count($parts) - 1;
                $st = @lstat($this->path.'/'.$prefix);
                if ($st === false) {
                    break;
                }
                $isDir = ($st['mode'] & 0170000) === 0040000;
                if ($last || (! $isDir && ! isset($deleted[$prefix]))) {
                    $blocking[$prefix] = true;
                    break;
                }
            }
        }
        if ($blocking !== []) {
            return $this->fetched->withCode('local_file_in_way', ['names' => array_keys($blocking)]);
        }

        foreach ([null, $new] as $source) {
            $attributes = $this->git(PullCommand::checkAttr($changed, $source), $overrides);
            if ($attributes['exit'] !== 0) {
                return $this->fetched->withCode('pull_failed');
            }
            if (self::anyFilter($attributes['output'])) {
                return $this->fetched->withCode('filtered_files');
            }
        }

        return null;
    }

    /** Diverged, or `shallow` when the clone is shallow (the history may simply not reach). */
    private function diverged(GitRepository $repo, int $ahead, int $behind): PullOutcome
    {
        if (is_file($repo->commonDir.'/shallow')) {
            return $this->fetched->withCode('shallow');
        }

        return $this->fetched->withCode('diverged', ['n' => $behind, 'm' => $ahead]);
    }

    /**
     * After an update that did not end `pulled` (other than the two ends
     * that wrote nothing): consistent at the fetched commit is `pulled`, at
     * the old head `not_writable` when git's text names a permission
     * problem and otherwise `update_failed` (git's text), at any other
     * commit `changed_meanwhile`; not consistent is `interrupted`, whatever
     * git said (part of the update may have been written).
     */
    private function afterUpdate(string $mergeText, string $gitError = ''): PullOutcome
    {
        $base = $this->fetched ?? PullOutcome::of('pull_failed', [], $this->remoteKey);
        if ($this->repo === null) {
            return PullOutcome::interrupted($this->from, $this->to, $base->fetched, $base->ahead, $base->behind, $this->remoteKey, $base->trackingMoved);
        }

        $verdict = Consistency::check($this->path, $this->repo, $this->from, $this->to, $this->helpers, $this->overrides);

        if (! $verdict['consistent']) {
            return PullOutcome::interrupted($this->from, $this->to, $base->fetched, $base->ahead, $base->behind, $this->remoteKey, $base->trackingMoved);
        }
        if ($verdict['head'] === $this->to) {
            return $base->withCode('pulled', ['n' => $this->behind], $this->behind, true);
        }
        if ($verdict['head'] === $this->from) {
            if (str_contains($mergeText, 'Permission denied') || str_contains($mergeText, 'insufficient permission')) {
                return $base->withCode('not_writable');
            }

            return $base->withCode('update_failed', ['git' => GitText::sanitise($gitError)]);
        }

        return $base->withCode('changed_meanwhile', [], null, true);
    }

    /**
     * A failed fetch, classified by git's and ssh's text (C locale): its
     * code and sentence values.
     *
     * @return array{0: string, 1: array<string, string>, 2: ?string}
     */
    private function fetchFailure(string $error, GitRepository $repo, string $trackingRef): array
    {
        $key = $this->remoteKey;

        $has = static function (array $markers) use ($error): bool {
            foreach ($markers as $marker) {
                if (stripos($error, $marker) !== false) {
                    return true;
                }
            }

            return false;
        };

        if ($has(['Host key verification failed'])) {
            return ['unknown_host_key', [], $key];
        }
        if ($has(['Permission denied (publickey'])) {
            return ['ssh_key_refused', [], $key];
        }
        if ($has(['terminal prompts disabled', 'could not read Username', 'could not read Password'])) {
            return ['credentials_missing', [], $key];
        }
        if ($has(['Authentication failed', 'returned error: 401', 'returned error: 403'])) {
            return ['credentials_refused', [], $key];
        }
        if (preg_match("/detected dubious ownership in repository at '([^']*)'/", $error, $m) === 1) {
            return [$this->isOwnRepository($m[1], $repo) ? 'other_owner' : 'remote_not_found', [], $key];
        }
        if ($has(['insufficient permission for adding an object']) || $this->permissionDeniedInside($error, $repo)) {
            return ['not_writable', [], $key];
        }
        // Another program's lock: git's text, or the tracking ref's own lock
        // file (git 2.53 then says only `reference already exists`).
        if (preg_match("/Unable to create '[^']*\\.lock': File exists/", $error) === 1 || $has(['cannot lock ref'])
            || file_exists($repo->commonDir.'/'.$trackingRef.'.lock')) {
            return ['busy', [], $key];
        }
        if ($has(["couldn't find remote ref"])) {
            return ['upstream_gone', [], $key];
        }
        if ($has(['shallow update not allowed'])) {
            return ['shallow', [], $key];
        }
        if (preg_match("/repository '[^']*' not found/", $error) === 1 || $has(['does not appear to be a git repository'])) {
            return ['remote_not_found', [], $key];
        }
        if (preg_match("/transport '[^']*' not allowed/", $error) === 1) {
            return ['unsupported_remote', [], $key];
        }
        if ($has(['Could not resolve host', 'Failed to connect to', 'Could not connect to server', 'Connection refused', 'Connection timed out', 'Network is unreachable', 'unable to connect', 'Could not resolve hostname', 'No route to host'])) {
            return ['unreachable', [], $key];
        }

        return ['fetch_failed', ['git' => GitText::sanitise($error)], $key];
    }

    /** A `Permission denied` line that names a path inside this repository. */
    private function permissionDeniedInside(string $error, GitRepository $repo): bool
    {
        foreach (preg_split('/\r?\n/', $error) ?: [] as $line) {
            if (! str_contains($line, 'Permission denied') || str_contains($line, 'Permission denied (')) {
                continue;
            }
            foreach ([$this->path, $repo->gitDir, $repo->commonDir] as $inside) {
                if ($inside !== '' && str_contains($line, $inside)) {
                    return true;
                }
            }
            if (preg_match('#(^|[\s\'"])\.git/#', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isOwnRepository(string $named, GitRepository $repo): bool
    {
        $named = rtrim($named, '/');
        foreach ([$this->path, $repo->gitDir, $repo->commonDir] as $own) {
            $own = rtrim($own, '/');
            if ($named === $own || realpath($named) === realpath($own)) {
                return true;
            }
        }

        return false;
    }

    /** The fetch exited 0 but refused to add new shallow roots (git prints a warning). */
    private static function shallowRejected(string $error): bool
    {
        return str_contains($error, 'shallow roots are not allowed to be updated')
            || str_contains($error, 'shallow update not allowed');
    }

    /**
     * The `--porcelain` line of $ref: its flag and its old and new object
     * ids, or null when git printed none for it.
     *
     * @return array{flag: string, old: string, new: string}|null
     */
    private static function porcelainLine(string $output, string $ref): ?array
    {
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (strlen($line) < 3) {
                continue;
            }
            $fields = explode(' ', substr($line, 2), 3);
            if (count($fields) === 3 && $fields[2] === $ref) {
                return ['flag' => $line[0], 'old' => $fields[0], 'new' => $fields[1]];
            }
        }

        return null;
    }

    /** Any path whose `filter` attribute is set (`check-attr -z` triples: path, attribute, value). */
    private static function anyFilter(string $output): bool
    {
        $fields = explode("\0", $output);
        for ($i = 0; $i + 2 < count($fields); $i += 3) {
            $value = $fields[$i + 2];
            if ($value !== 'unspecified' && $value !== 'unset') {
                return true;
            }
        }

        return false;
    }

    private static function refusedBeforeWriting(string $text): bool
    {
        foreach (self::PRE_WRITE_REFUSALS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** The commit HEAD resolves to, or null (unborn, or the read failed). */
    private function currentHead(PullRunner $runner): ?string
    {
        try {
            $head = $runner->run(PullCommand::headCommit(), $this->path, $this->repo);
        } catch (GitFailure) {
            return null;
        }
        $oid = trim($head['output']);

        return $head['exit'] === 0 && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $oid) === 1 ? $oid : null;
    }

    /**
     * HEAD right after the update: read within the pull's deadline, or,
     * when too little of it is left, under the consistency check's own
     * budget (an update's end must not be left unexamined).
     */
    private function headAfterUpdate(): ?string
    {
        try {
            $head = $this->runner->run(PullCommand::headCommit(), $this->path, $this->repo);
        } catch (GitFailure $e) {
            if ($e->code() !== 'git_timeout') {
                return null;
            }

            return $this->currentHead(new PullRunner(microtime(true) + PullSettings::consistencySeconds(), $this->helpers));
        }
        $oid = trim($head['output']);

        return $head['exit'] === 0 && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $oid) === 1 ? $oid : null;
    }

    /** @return list<string> */
    private function filterOverrides(GitRepository $repo): array
    {
        return $this->overrides ??= $this->runner->filterOverrides($this->path, $repo);
    }

    /**
     * @param list<string> $overrides
     * @return array{exit: int, output: string, error: string, timed_out: bool}
     */
    private function git(PullCommand $command, array $overrides = []): array
    {
        return $this->runner->run($command, $this->path, $this->repo, $overrides);
    }
}
