<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Describe\MaterialFiles;
use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use ClarionApp\ProjectPortfolio\Git\StatusParser;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use ClarionApp\ProjectPortfolio\Notes\UncommittedStatus;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Throwable;

/**
 * One check, steps 1-6 (steps 1-5 are ProjectGates). The claim is
 * already held (the job or the sweep won it); this method never writes
 * (the writer does).
 *
 * A location with no stored `fingerprint` (a new project, or the first
 * check after a move here) is checked with the first-check rules: the kind is decided afresh, `last_change_at` and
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

        // Steps 1-5: the gates (allowed roots, not a link, still a
        // directory, not replaced, readable, the kind).
        $gate = ProjectGates::open($row);
        if (!$gate->ok) {
            return $gate->isMissing()
                ? ScanOutcome::missing()
                : ScanOutcome::error((string) $gate->code);
        }

        $path = (string) $gate->path;
        $runner = $gate->runner;
        $repo = $gate->repository;
        $kind = $gate->kind;
        $deadline = $gate->deadline;

        // 6. Listing, facts, manifest, languages, fingerprints — all under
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

    /** The git check, with the first-check and later rules. */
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
        $materialFingerprint = MaterialFiles::fingerprint($path, $files);
        self::within($deadline);
        $languages = self::languagesOf($files, $manifest);
        $facts = GitFacts::of($path, $statusRaw, $lastCommitRaw, $commits7d, $commits30d);

        [$lastChangeAtTs, $gitUncommittedSinceTs] = self::gitTimes($record, $row, $facts);
        [$noteFingerprint, $noteUncommittedCount] = self::gitNoteState($state);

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
            materialFingerprint: $materialFingerprint,
            noteFingerprint: $noteFingerprint,
            noteUncommittedCount: $noteUncommittedCount,
        );
    }

    /**
     * What the check saw, for change notes, from the status it already
     * ran (no further git process, no file opened): the note fingerprint
     * of the head, the branch (cut as the record stores it) and the
     * uncommitted entries without possibly secret or vendored names, and
     * how many such entries there are. Never throws: when it cannot be
     * computed the result is [null, null] and the writer leaves the note
     * columns as they were, so the check's facts are still written.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function gitNoteState(array $state): array
    {
        try {
            $entries = [];
            foreach ($state['entries'] as $entry) {
                $path = (string) $entry['path'];
                if (SecretPatterns::matches($path)) {
                    continue;
                }
                $entries[] = ['status' => UncommittedStatus::of($entry), 'path' => $path];
            }

            $fingerprint = NoteFingerprint::git(
                $state['oid'],
                TextCut::cut($state['branch'], 255),
                (bool) $state['detached'],
                $entries,
            );

            return [$fingerprint, count($entries)];
        } catch (Throwable) {
            return [null, null];
        }
    }

    /** The plain check, with the first-check and later rules. */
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
        $materialFingerprint = MaterialFiles::fingerprint($path, $files);
        self::within($deadline);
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
            materialFingerprint: $materialFingerprint,
            // The plain note fingerprint is the scan's own plain
            // fingerprint; the listed files become the starting listing.
            noteFingerprint: $facts['fingerprint'],
            plainFiles: $files,
        );
    }

    /**
     * The git `last_change_at` and `git_uncommitted_since`:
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
     * The plain `last_change_at`: first check = the newest mtime of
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

    /** The check_seconds deadline (checked between the steps). */
    private static function within(float $deadline): void
    {
        if (microtime(true) > $deadline) {
            throw new CheckTimeout();
        }
    }
}
