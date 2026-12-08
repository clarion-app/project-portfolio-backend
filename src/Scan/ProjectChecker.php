<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use ClarionApp\ProjectPortfolio\Git\StatusParser;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;

/**
 * SCAN "One check", steps 1-6. The claim is already held (the job or the
 * sweep won it); this method never writes (the writer does).
 *
 * A location with no stored `fingerprint` (a new project, or the first
 * check after a move here) is checked with the first-check rules
 * (research R6): the kind is decided afresh, `last_change_at` and
 * `git_uncommitted_since` are computed as for a new project, and
 * `first_seen_at` is kept.
 */
final class ProjectChecker
{
    /**
     * Run one check of this node's location for the project and return
     * the outcome. A gate failure (or a git command failure) is an error
     * outcome; an absent directory is a missing outcome; both keep the
     * stored facts (the writer decides what is stored).
     */
    public static function checkClaimed(string $nodeId, string $projectId): ScanOutcome
    {
        $row = ProjectLocation::where('node_id', $nodeId)->where('project_id', $projectId)->first();
        if ($row === null) {
            // The row is gone (removed during the check): the writer
            // discards the write, so the code is never persisted.
            return ScanOutcome::error('check_timeout');
        }

        $record = Project::withTrashed()->where('id', $projectId)->first();
        if ($record === null || $record->trashed()) {
            return ScanOutcome::error('check_timeout');
        }

        $path = (string) $row->path;

        // 1. The stored path (the real path recorded when it was added or
        // moved) is inside the allowed roots (SCAN step 1). It is judged as
        // stored, not resolved, so a folder moved out of the roots and
        // linked back is "relocated" (step 2), not outside the roots. When
        // the root entry is itself the replaced directory, the roots now
        // resolve through the link (DM U3), so the resolved path counts too.
        $real = realpath($path);
        if (!AllowedRoots::contains($path) && ($real === false || !AllowedRoots::contains($real))) {
            return ScanOutcome::error('outside_allowed');
        }

        // 2. lstat: a symbolic link, or absent / not a directory.
        $st = @lstat($path);
        if ($st !== false && (($st['mode'] & 0170000) === 0120000)) {
            return ScanOutcome::error('relocated');
        }
        if ($st === false || (($st['mode'] & 0170000) !== 0040000)) {
            return ScanOutcome::missing();
        }

        // 3. A directory above it was replaced by a link.
        if (realpath($path) !== $path) {
            return ScanOutcome::error('relocated');
        }

        // 4. Not readable.
        if (!self::readable($path)) {
            return ScanOutcome::error('unreadable');
        }

        $deadline = microtime(true) + (float) config('project-portfolio.check_seconds', 20);
        $runner = new GitRunner($deadline);

        // 5. The kind.
        $gitSt = @lstat($path.'/.git');
        $hasGit = $gitSt !== false
            && in_array($gitSt['mode'] & 0170000, [0040000, 0100000, 0120000], true);

        $kind = 'plain';
        $repo = null;
        if ($hasGit) {
            try {
                $repo = $runner->detect($path);
                $kind = 'git';
            } catch (GitFailure $e) {
                if ($e->code() === 'git_outside_allowed') {
                    return ScanOutcome::error('git_outside_allowed');
                }
                // A real .git directory that git cannot read (another
                // account's repository, a corrupt one) is an error on the
                // project, never a silent switch to plain (spec edge case).
                // A stray .git file or link that is not a repository is
                // plain (R4).
                if (($gitSt['mode'] & 0170000) === 0040000) {
                    return ScanOutcome::error($e->code());
                }
                // git could not confirm $path as the repository root (the
                // top level is elsewhere, or .git is not a repository):
                // plain (R4).
                $kind = 'plain';
            }
        }

        // 6. Listing, facts, manifest, languages, fingerprint — all under
        //    the check_seconds deadline (checked between the steps).
        try {
            if ($kind === 'git') {
                $outcome = self::gitOutcome($path, $runner, $repo, $record, $row, $deadline);
            } else {
                $outcome = self::plainOutcome($path, $runner, $record, $row, $deadline);
            }
        } catch (CheckTimeout) {
            return ScanOutcome::error('check_timeout');
        } catch (GitFailure $e) {
            return ScanOutcome::error($e->code());
        }

        return $outcome;
    }

    /** The git check (steps 6, first-check and later rules per R6). */
    private static function gitOutcome(
        string $path,
        GitRunner $runner,
        GitRepository $repo,
        Project $record,
        ProjectLocation $row,
        float $deadline,
    ): ScanOutcome {
        $statusRaw = $runner->status($path, $repo);
        self::within($deadline);
        $state = (new StatusParser())->parse($statusRaw);

        $lastCommitRaw = null;
        if ($state['oid'] !== null) {
            $lastCommitRaw = $runner->lastCommit($path, $repo);
        }
        self::within($deadline);

        $nowTs = now()->getTimestamp();
        $commits7d = $state['oid'] !== null ? $runner->commitCount($path, $repo, $nowTs - 7 * 86400) : null;
        self::within($deadline);
        $commits30d = $state['oid'] !== null ? $runner->commitCount($path, $repo, $nowTs - 30 * 86400) : null;
        self::within($deadline);

        $list = $runner->lsFiles($path, $repo, SecretPatterns::pathspecs());
        $files = (new FileLister())->list($path, $list);
        self::within($deadline);

        $manifest = Manifests::read($path, $files, (int) config('project-portfolio.manifest_max_bytes', 262144));
        $languages = self::languagesOf($files, $manifest);
        $facts = GitFacts::of($path, $statusRaw, $lastCommitRaw, $commits7d, $commits30d);

        [$lastChangeAtTs, $gitUncommittedSinceTs] = self::gitTimes($record, $row, $facts);

        return new ScanOutcome(
            kind: 'git',
            missing: false,
            errorCode: null,
            errorMessage: null,
            fingerprint: Fingerprint::git($state['oid'], $state['branch'], $facts['uncommittedPart']),
            uncommittedFingerprint: Fingerprint::uncommitted($facts['uncommittedPart']),
            headOid: $state['oid'],
            gitBranch: $facts['branch'],
            gitDetached: $facts['detached'],
            gitHasUpstream: $facts['hasUpstream'],
            gitAhead: $facts['ahead'],
            gitBehind: $facts['behind'],
            gitUncommitted: $facts['uncommitted'],
            gitUncommittedSinceTs: $gitUncommittedSinceTs,
            gitLastCommitAtTs: $facts['lastCommitAtTs'],
            gitLastCommitSubject: $facts['lastCommitSubject'],
            gitCommits7d: $facts['commits7d'],
            gitCommits30d: $facts['commits30d'],
            plainNewestMtimeTs: null,
            fileCount: count($files),
            fileCountCapped: $list->capped,
            manifestKind: $manifest['kind'] ?? null,
            manifestName: $manifest['name'] ?? null,
            manifestDescription: $manifest['description'] ?? null,
            languages: $languages,
            lastChangeAtTs: $lastChangeAtTs,
        );
    }

    /** The plain check (steps 6, first-check and later rules per R6). */
    private static function plainOutcome(
        string $path,
        GitRunner $runner,
        Project $record,
        ProjectLocation $row,
        float $deadline,
    ): ScanOutcome {
        $list = $runner->lsFilesPlain($path, SecretPatterns::pathspecs());
        $files = (new FileLister())->list($path, $list);
        self::within($deadline);

        $manifest = Manifests::read($path, $files, (int) config('project-portfolio.manifest_max_bytes', 262144));
        $languages = self::languagesOf($files, $manifest);
        $facts = PlainFacts::of($files);

        $lastChangeAtTs = self::plainTime($record, $row, $facts);

        return new ScanOutcome(
            kind: 'plain',
            missing: false,
            errorCode: null,
            errorMessage: null,
            fingerprint: $facts['fingerprint'],
            uncommittedFingerprint: null,
            headOid: null,
            gitBranch: null,
            gitDetached: false,
            gitHasUpstream: false,
            gitAhead: null,
            gitBehind: null,
            gitUncommitted: null,
            gitUncommittedSinceTs: null,
            gitLastCommitAtTs: null,
            gitLastCommitSubject: null,
            gitCommits7d: null,
            gitCommits30d: null,
            plainNewestMtimeTs: $facts['newestMtimeTs'],
            fileCount: $facts['fileCount'],
            fileCountCapped: $list->capped,
            manifestKind: $manifest['kind'] ?? null,
            manifestName: $manifest['name'] ?? null,
            manifestDescription: $manifest['description'] ?? null,
            languages: $languages,
            lastChangeAtTs: $lastChangeAtTs,
        );
    }

    /**
     * R6, the git `last_change_at` and `git_uncommitted_since`:
     *
     * - first check (no stored fingerprint): `last_change_at` = max(last
     *   commit time, U), or `first_seen_at` for an empty repository with
     *   no U; `git_uncommitted_since` = U (or `last_change_at` when U is
     *   undefined) when there is uncommitted work, else null.
     * - later check: `last_change_at` = max(previous, last commit time,
     *   now when the branch or the uncommitted part changed);
     *   `git_uncommitted_since` = now when the uncommitted fingerprint
     *   changed to a non-empty value, kept while unchanged, null when
     *   the work tree is clean.
     *
     * @return array{0: int, 1: ?int}
     */
    private static function gitTimes(Project $record, ProjectLocation $row, array $facts): array
    {
        $firstSeenTs = $record->first_seen_at !== null
            ? $record->first_seen_at->getTimestamp()
            : now()->getTimestamp();
        $previousTs = $record->last_change_at !== null
            ? $record->last_change_at->getTimestamp()
            : $firstSeenTs;
        $now = now()->getTimestamp();

        if ($row->fingerprint === null) {
            // First check.
            $candidates = array_filter([
                $facts['lastCommitAtTs'],
                $facts['uncommittedMtimeTs'],
            ], static fn (?int $ts): bool => $ts !== null);
            $lastChangeAtTs = $candidates === [] ? $firstSeenTs : max($candidates);

            $gitUncommittedSinceTs = null;
            if ($facts['uncommitted'] > 0) {
                $gitUncommittedSinceTs = $facts['uncommittedMtimeTs'] ?? $lastChangeAtTs;
            }

            return [$lastChangeAtTs, $gitUncommittedSinceTs];
        }

        // Later check.
        $lastChangeAtTs = max($previousTs, $facts['lastCommitAtTs'] ?? 0);
        $branchChanged = $record->git_branch !== $facts['branch'];
        $uncommittedChanged = $row->uncommitted_fingerprint !== Fingerprint::uncommitted($facts['uncommittedPart']);
        if ($branchChanged || $uncommittedChanged) {
            $lastChangeAtTs = max($lastChangeAtTs, $now);
        }

        if ($facts['uncommitted'] === 0) {
            $gitUncommittedSinceTs = null; // clean
        } elseif ($uncommittedChanged) {
            $gitUncommittedSinceTs = $now;
        } else {
            $gitUncommittedSinceTs = $record->git_uncommitted_since !== null
                ? $record->git_uncommitted_since->getTimestamp()
                : $now;
        }

        return [$lastChangeAtTs, $gitUncommittedSinceTs];
    }

    /**
     * R6, the plain `last_change_at`: first check = the newest mtime of
     * the listed regular files, or `first_seen_at` when none; later
     * check = the newest mtime when it is greater than the previous
     * `last_change_at`, otherwise now (the change is not explained by a
     * newer mtime: files removed, renamed, or copied in with old mtimes).
     * A check with no change keeps the previous value.
     */
    private static function plainTime(Project $record, ProjectLocation $row, array $facts): int
    {
        $firstSeenTs = $record->first_seen_at !== null
            ? $record->first_seen_at->getTimestamp()
            : now()->getTimestamp();
        $previousTs = $record->last_change_at !== null
            ? $record->last_change_at->getTimestamp()
            : $firstSeenTs;

        if ($row->fingerprint === null) {
            // First check.
            return $facts['newestMtimeTs'] ?? $firstSeenTs;
        }

        if ($row->fingerprint === $facts['fingerprint']) {
            // No change.
            return $previousTs;
        }

        // Later change.
        return ($facts['newestMtimeTs'] !== null && $facts['newestMtimeTs'] > $previousTs)
            ? $facts['newestMtimeTs']
            : now()->getTimestamp();
    }

    /**
     * The languages of the listed files plus the manifest hint, sorted by
     * count (descending) then name (ascending), capped at 12.
     *
     * @param list<array{path: string, size: int, mtime: int}> $files
     * @return list<string>|null
     */
    private static function languagesOf(array $files, ?array $manifest): ?array
    {
        $counts = [];
        foreach ($files as $file) {
            $base = basename($file['path']);
            $lang = Languages::ofName($base) ?? Languages::ofExtension($base);
            if ($lang !== null) {
                $counts[$lang] = ($counts[$lang] ?? 0) + 1;
            }
        }
        if ($manifest !== null && $manifest['hint'] !== null) {
            $counts[$manifest['hint']] = ($counts[$manifest['hint']] ?? 0) + 1;
        }

        if ($counts === []) {
            return null;
        }

        uksort($counts, static fn (string $a, string $b): int => $counts[$b] <=> $counts[$a] ?: strcmp($a, $b));

        return array_slice(array_keys($counts), 0, 12);
    }

    /** The `is_readable` plus `opendir` gate (mirrors the add's gate). */
    private static function readable(string $path): bool
    {
        if (!is_readable($path)) {
            return false;
        }

        $handle = @opendir($path);
        if ($handle === false) {
            return false;
        }

        closedir($handle);

        return true;
    }

    /** The check_seconds deadline (checked between the steps). */
    private static function within(float $deadline): void
    {
        if (microtime(true) > $deadline) {
            throw new CheckTimeout();
        }
    }
}

/**
 * The check_seconds deadline passed (checked between the steps; a hung
 * call the operating system blocks is not interrupted — its claim lapses
 * after claim_seconds, research R8).
 */
final class CheckTimeout extends \RuntimeException
{
}
