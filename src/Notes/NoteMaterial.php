<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonImmutable;

/**
 * What one change-note request may say about a project, as read by the
 * material reader, and the state it was read from ($gathered).
 *
 * Branch names are as shown: the branch, or "detached" for a detached
 * head. The statements are fixed sentences the reader adds to a section
 * (a rewrite, a commit that no longer exists, a step that was not
 * available). The counts say what the reader already left out; the
 * request adds what it cuts to fit its budget.
 *
 * `changeKind` is what the note is stored as (`commits`, `branch_switched`,
 * `history_rewritten`, `uncommitted` or `files`); `fileCap` is the listing
 * cap a capped comparison was limited to.
 */
final class NoteMaterial
{
    /**
     * @param list<string> $branchStatements
     * @param list<string> $subjects newest first
     * @param list<string> $subjectStatements
     * @param list<array{path: string, added: ?int, removed: ?int, binary: bool}> $diffEntries largest first
     * @param array{files: int, added: int, removed: int}|null $diffTotals over every entry read; null without diff statistics
     * @param list<string> $diffStatements
     * @param list<array{status: string, path: string}> $uncommitted new, modified or deleted
     * @param list<array{status: string, path: string, weight: int}> $changedFiles added, modified or removed, largest first
     */
    public function __construct(
        public readonly string $projectName,
        public readonly string $kind,
        public readonly CarbonImmutable $periodStart,
        public readonly CarbonImmutable $periodEnd,
        public readonly NoteBase $gathered,
        public readonly ?string $branch = null,
        public readonly ?string $previousBranch = null,
        public readonly array $branchStatements = [],
        public readonly array $subjects = [],
        public readonly int $subjectsLeftOut = 0,
        public readonly array $subjectStatements = [],
        public readonly array $diffEntries = [],
        public readonly ?array $diffTotals = null,
        public readonly int $diffLeftOut = 0,
        public readonly int $diffSecretCount = 0,
        public readonly array $diffStatements = [],
        public readonly array $uncommitted = [],
        public readonly int $uncommittedLeftOut = 0,
        public readonly int $uncommittedSecretCount = 0,
        public readonly ?int $uncommittedAtLastNote = null,
        public readonly array $changedFiles = [],
        public readonly int $changedLeftOut = 0,
        public readonly bool $changedCapped = false,
        public readonly string $changeKind = 'commits',
        public readonly int $fileCap = 5000,
    ) {
    }
}
