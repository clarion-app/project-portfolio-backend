<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonImmutable;
use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use ClarionApp\ProjectPortfolio\Git\StatusParser;
use ClarionApp\ProjectPortfolio\Models\NoteListing;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Scan\CheckTimeout;
use ClarionApp\ProjectPortfolio\Scan\FileLister;
use ClarionApp\ProjectPortfolio\Scan\GateResult;
use ClarionApp\ProjectPortfolio\Scan\ProjectGates;
use ClarionApp\ProjectPortfolio\Scan\SecretPatterns;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Support\Carbon;

/**
 * Reads what a change note may say about this node's location of a
 * project, under the same gates as the scan (`ProjectGates`) and within
 * their `check_seconds` deadline. Never opens a file, never writes, never
 * contacts a remote.
 *
 * A repository: `status` first, whose head is the one every range below is
 * pinned to (a commit made while reading belongs to the next note). With
 * the starting commit B and the head H:
 *
 * 1. no head yet: no commits;
 * 2. no starting commit: every commit of H, line counts from the empty tree;
 * 3. B = H: no commits;
 * 4. B an ancestor of H: the commits of B..H, line counts B → H;
 * 5. otherwise (history rewritten, or a switch onto other history): the
 *    commits since the common commit, or the 20 newest of H when there is
 *    none; line counts B → H;
 * 6. B no longer exists: the 20 newest of H, no line counts.
 *
 * `status`, the probes and the subjects are required: a failure or the
 * deadline refuses the attempt with the check's code. The commit count and
 * then the line counts are optional: a git timeout, a git failure or the
 * deadline drops that step and every later one, and the material says so.
 * The uncommitted names are always given (with the count at the starting
 * point). Possibly secret or vendored names are left out and counted.
 *
 * A plain directory: the scan's own listing, compared with the starting
 * listing stored for it: added, modified (size or mtime) and removed
 * names, largest change first. A missing or mismatched starting listing,
 * or another kind than the starting point's, is a rebase. A state equal
 * to the starting point is nothing to note.
 */
final class NoteMaterialReader
{
    /** The newest subjects sent when the range cannot be told. */
    public const FALLBACK_SUBJECTS = 20;

    /** At most this many entries per section. */
    public const MAX_ENTRIES = 500;

    public const REWRITE = 'History was rewritten or the branch was switched since the last note.';

    public const BASE_GONE = 'The previous commit no longer exists, so line counts are not available.';

    public const EVERY_COMMIT = 'The note covers every commit made so far.';

    public const NO_COUNT = 'The commit count was not available.';

    public const NO_LINE_COUNTS = 'Line counts were not available.';

    public const CUT_SHORT = 'Line counts cover only the first 50,000 files.';

    public const DETACHED = 'detached';

    public static function read(string $nodeId, string $projectId, NoteClaim $claim): NoteMaterialOutcome
    {
        $row = ProjectLocation::query()->where('node_id', $nodeId)->where('project_id', $projectId)->first();
        $project = Project::withTrashed()->where('id', $projectId)->first();
        if ($row === null || $project === null) {
            return NoteMaterialOutcome::refused(NoteMaterialOutcome::DIRECTORY_MISSING);
        }

        $gate = ProjectGates::open($row);
        if (! $gate->ok) {
            return NoteMaterialOutcome::refused(
                $gate->isMissing() ? NoteMaterialOutcome::DIRECTORY_MISSING : (string) $gate->code,
            );
        }

        $at = Carbon::now()->toImmutable();

        try {
            return $gate->kind === 'git' && $gate->repository !== null
                ? self::readGit($gate, $row, $project, $at)
                : self::readPlain($gate, $row, $project, $at);
        } catch (CheckTimeout) {
            return NoteMaterialOutcome::refused('check_timeout');
        } catch (GitFailure $e) {
            return NoteMaterialOutcome::refused($e->code());
        }
    }

    private static function readGit(GateResult $gate, ProjectLocation $row, Project $project, CarbonImmutable $at): NoteMaterialOutcome
    {
        $path = (string) $gate->path;
        $runner = $gate->runner;
        $repo = $gate->repository;

        $state = (new StatusParser())->parse($runner->status($path, $repo));
        self::within($gate->deadline);

        $entries = [];
        $secret = 0;
        foreach ($state['entries'] as $entry) {
            $name = (string) $entry['path'];
            if (SecretPatterns::matches($name)) {
                $secret++;

                continue;
            }
            $entries[] = ['status' => UncommittedStatus::of($entry), 'path' => $name];
        }

        $head = $state['oid'];
        $detached = (bool) $state['detached'];
        $branch = $detached ? null : TextCut::cut($state['branch'], 255);
        $fingerprint = NoteFingerprint::git($head, $branch, $detached, $entries);
        $gathered = new NoteBase(
            kind: 'git',
            fingerprint: $fingerprint,
            at: $at,
            headOid: $head,
            branch: $branch,
            detached: $detached,
            uncommittedCount: count($entries),
        );

        if ($row->note_base_kind !== 'git') {
            return NoteMaterialOutcome::rebase($gathered);
        }
        if ($fingerprint === $row->note_base_fingerprint) {
            return NoteMaterialOutcome::nothing();
        }

        $range = self::range($runner, $path, $repo, $row->note_base_head_oid, $head, $gate->deadline);
        $optional = self::optionalSteps($runner, $path, $repo, $range, $gate->deadline);

        $shownBefore = $row->note_base_detached ? self::DETACHED : $row->note_base_branch;
        $shownNow = $detached ? self::DETACHED : $branch;
        $switched = $shownBefore !== $shownNow;

        $subjectStatements = $range['subjectStatements'];
        $subjectsLeftOut = 0;
        if ($optional['count'] !== null) {
            $subjectsLeftOut = max(0, $optional['count'] - count($range['subjects']));
        }
        $subjectStatements = [...$subjectStatements, ...$optional['subjectStatements']];

        usort($entries, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $uncommitted = array_slice($entries, 0, self::MAX_ENTRIES);

        $numstat = $optional['numstat'];
        $hasCommits = $range['subjects'] !== [] || ($optional['count'] ?? 0) > 0;

        return NoteMaterialOutcome::ready(new NoteMaterial(
            projectName: (string) $project->name,
            kind: 'git',
            periodStart: self::periodStart($row, $at),
            periodEnd: $at,
            gathered: $gathered,
            branch: $shownNow,
            previousBranch: $switched ? $shownBefore : null,
            branchStatements: $range['branchStatements'],
            subjects: $range['subjects'],
            subjectsLeftOut: $subjectsLeftOut,
            subjectStatements: $subjectStatements,
            diffEntries: $numstat['entries'] ?? [],
            diffTotals: $numstat === null ? null : [
                'files'   => (int) $numstat['total_files'],
                'added'   => (int) $numstat['total_added'],
                'removed' => (int) $numstat['total_removed'],
            ],
            diffLeftOut: $numstat === null ? 0
                : max(0, (int) $numstat['total_files'] - (int) $numstat['secret_count'] - count($numstat['entries'])),
            diffSecretCount: $numstat === null ? 0 : (int) $numstat['secret_count'],
            diffStatements: $optional['diffStatements'],
            uncommitted: $uncommitted,
            uncommittedLeftOut: count($entries) - count($uncommitted),
            uncommittedSecretCount: $secret,
            uncommittedAtLastNote: $row->note_base_uncommitted_count === null ? null : (int) $row->note_base_uncommitted_count,
            changeKind: match (true) {
                $switched            => 'branch_switched',
                $range['rewritten']  => 'history_rewritten',
                $hasCommits          => 'commits',
                default              => 'uncommitted',
            },
        ));
    }

    /**
     * The required history steps: which commits are new since the starting
     * commit $base, pinned to $head (the six cases above).
     *
     * @return array{subjects: list<string>, subjectStatements: list<string>, branchStatements: list<string>, rewritten: bool, count: ?array{0: ?string, 1: string}, diffFrom: ?string, head: string}
     */
    private static function range(GitRunner $runner, string $path, GitRepository $repo, ?string $base, ?string $head, float $deadline): array
    {
        $range = [
            'subjects'          => [],
            'subjectStatements' => [],
            'branchStatements'  => [],
            'rewritten'         => false,
            'count'             => null,
            'diffFrom'          => null,
            'head'              => (string) $head,
        ];

        if ($head === null || $base === $head) {
            return $range;
        }

        if ($base === null) {
            $range['subjects'] = $runner->rangeSubjects($path, $repo, null, $head);
            $range['subjectStatements'][] = self::EVERY_COMMIT;
            $range['count'] = [null, $head];
            $range['diffFrom'] = GitRunner::emptyTree(strlen($head));
            self::within($deadline);

            return $range;
        }

        $exists = $runner->commitExists($path, $repo, $base);
        self::within($deadline);
        if (! $exists) {
            $range['rewritten'] = true;
            $range['branchStatements'] = [self::REWRITE, self::BASE_GONE];
            $range['subjects'] = self::newest($runner->rangeSubjects($path, $repo, null, $head));
            self::within($deadline);

            return $range;
        }

        $ancestor = $runner->isAncestor($path, $repo, $base, $head);
        self::within($deadline);
        if ($ancestor) {
            $range['subjects'] = $runner->rangeSubjects($path, $repo, $base, $head);
            $range['count'] = [$base, $head];
            $range['diffFrom'] = $base;
            self::within($deadline);

            return $range;
        }

        $range['rewritten'] = true;
        $range['branchStatements'] = [self::REWRITE];
        $range['diffFrom'] = $base;
        $common = $runner->mergeBase($path, $repo, $base, $head);
        self::within($deadline);
        if ($common !== null) {
            $range['subjects'] = $runner->rangeSubjects($path, $repo, $common, $head);
            $range['count'] = [$common, $head];
        } else {
            $range['subjects'] = self::newest($runner->rangeSubjects($path, $repo, null, $head));
        }
        self::within($deadline);

        return $range;
    }

    /**
     * The optional steps, in order: the commit count, then the line counts.
     * A git timeout, a git failure or the deadline drops the step and every
     * later one, with a statement.
     *
     * @param array{count: ?array{0: ?string, 1: string}, diffFrom: ?string, head: string} $range
     * @return array{count: ?int, numstat: ?array<string, mixed>, subjectStatements: list<string>, diffStatements: list<string>}
     */
    private static function optionalSteps(GitRunner $runner, string $path, GitRepository $repo, array $range, float $deadline): array
    {
        $result = ['count' => null, 'numstat' => null, 'subjectStatements' => [], 'diffStatements' => []];
        $going = true;

        if ($range['count'] !== null) {
            try {
                [$from, $to] = $range['count'];
                $result['count'] = $runner->rangeCount($path, $repo, $from, $to);
                self::within($deadline);
            } catch (CheckTimeout|GitFailure $e) {
                self::rethrowUnlessDroppable($e);
                $result['count'] = null;
                $result['subjectStatements'][] = self::NO_COUNT;
                $going = false;
            }
        }

        if ($range['diffFrom'] !== null) {
            if (! $going) {
                $result['diffStatements'][] = self::NO_LINE_COUNTS;

                return $result;
            }
            try {
                $numstat = $runner->diffNumstat($path, $repo, $range['diffFrom'], $range['head']);
                self::within($deadline);
                $result['numstat'] = $numstat;
                if (! empty($numstat['cut_short'])) {
                    $result['diffStatements'][] = self::CUT_SHORT;
                }
            } catch (CheckTimeout|GitFailure $e) {
                self::rethrowUnlessDroppable($e);
                $result['numstat'] = null;
                $result['diffStatements'][] = self::NO_LINE_COUNTS;
            }
        }

        return $result;
    }

    /** Only a timeout, a git failure or the deadline may drop an optional step. */
    private static function rethrowUnlessDroppable(CheckTimeout|GitFailure $e): void
    {
        if ($e instanceof GitFailure && ! in_array($e->code(), ['git_timeout', 'git_failed'], true)) {
            throw $e;
        }
    }

    private static function readPlain(GateResult $gate, ProjectLocation $row, Project $project, CarbonImmutable $at): NoteMaterialOutcome
    {
        $path = (string) $gate->path;
        $list = $gate->runner->lsFilesPlain($path, SecretPatterns::pathspecs());
        $files = (new FileLister())->list($path, $list);
        self::within($gate->deadline);

        $fingerprint = NoteFingerprint::plain($files);
        $gathered = new NoteBase(
            kind: 'plain',
            fingerprint: $fingerprint,
            at: $at,
            listing: NoteListingCodec::encode($files),
            listingCount: count($files),
            listingCapped: $list->capped,
        );

        if ($row->note_base_kind !== 'plain') {
            return NoteMaterialOutcome::rebase($gathered);
        }
        if ($fingerprint === $row->note_base_fingerprint) {
            return NoteMaterialOutcome::nothing();
        }

        $listing = NoteListing::query()
            ->where('node_id', $row->node_id)
            ->where('project_id', $row->project_id)
            ->first();
        if ($listing === null || $listing->fingerprint !== $row->note_base_fingerprint) {
            return NoteMaterialOutcome::rebase($gathered);
        }
        $before = NoteListingCodec::decode((string) $listing->entries);
        if (count($before) !== (int) $listing->entry_count) {
            return NoteMaterialOutcome::rebase($gathered);
        }

        $changed = self::compareListings($before, $files);
        $kept = array_slice($changed, 0, self::MAX_ENTRIES);

        return NoteMaterialOutcome::ready(new NoteMaterial(
            projectName: (string) $project->name,
            kind: 'plain',
            periodStart: self::periodStart($row, $at),
            periodEnd: $at,
            gathered: $gathered,
            changedFiles: $kept,
            changedLeftOut: count($changed) - count($kept),
            changedCapped: (bool) $listing->capped || $list->capped,
            changeKind: 'files',
            fileCap: max(1, (int) config('project-portfolio.file_cap', 5000)),
        ));
    }

    /**
     * Added, modified (size or mtime) and removed files between two
     * listings, largest change in bytes first, ties by path.
     *
     * @param list<array{path: string, size: int, mtime: int}> $before
     * @param list<array{path: string, size: int, mtime: int}> $now
     * @return list<array{status: string, path: string, weight: int}>
     */
    private static function compareListings(array $before, array $now): array
    {
        $old = [];
        foreach ($before as $file) {
            $old[$file['path']] = $file;
        }

        $changed = [];
        foreach ($now as $file) {
            $previous = $old[$file['path']] ?? null;
            unset($old[$file['path']]);
            if ($previous === null) {
                $changed[] = ['status' => 'added', 'path' => $file['path'], 'weight' => $file['size']];
            } elseif ($previous['size'] !== $file['size'] || $previous['mtime'] !== $file['mtime']) {
                $changed[] = ['status' => 'modified', 'path' => $file['path'], 'weight' => abs($file['size'] - $previous['size'])];
            }
        }
        foreach ($old as $file) {
            $changed[] = ['status' => 'removed', 'path' => (string) $file['path'], 'weight' => $file['size']];
        }

        usort($changed, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight'] ?: strcmp($a['path'], $b['path']));

        return $changed;
    }

    /** @param list<string> $subjects */
    private static function newest(array $subjects): array
    {
        return array_slice($subjects, 0, self::FALLBACK_SUBJECTS);
    }

    private static function periodStart(ProjectLocation $row, CarbonImmutable $at): CarbonImmutable
    {
        $since = $row->note_base_at === null ? $at : CarbonImmutable::instance($row->note_base_at);

        return $since->greaterThan($at) ? $at : $since;
    }

    private static function within(float $deadline): void
    {
        if (microtime(true) > $deadline) {
            throw new CheckTimeout();
        }
    }
}
