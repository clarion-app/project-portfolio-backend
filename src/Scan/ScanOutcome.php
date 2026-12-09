<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * The result of one check. Carries what the writer
 * stores: the kind, the missing flag, the error (code and fixed
 * sentence), the fingerprints (per node), the git facts, the plain
 * facts, the manifest, the languages, the computed `last_change_at`, and
 * the material fingerprint (per node; null when the listing is empty).
 *
 * For change notes a successful outcome also carries the note
 * fingerprint (what the check saw: git head, branch and uncommitted
 * names, or the plain listing's fingerprint), the listed files of a plain
 * directory (its starting listing) and, for git, how many non-secret
 * uncommitted entries it saw. A null note fingerprint means the note
 * state could not be computed; the writer then leaves every note column
 * as it was.
 *
 * Times are raw integer timestamps (seconds); the writer converts them
 * to the stored `Y-m-d H:i:s` form. An `error` or `missing` outcome
 * carries no facts: the writer keeps the stored facts and only records
 * the error, the missing flag, the check bookkeeping and the cleared
 * claim.
 */
final class ScanOutcome
{
    public function __construct(
        public ?string $kind,
        public bool $missing,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?string $fingerprint,
        public ?string $uncommittedFingerprint,
        public ?string $headOid,
        public ?string $gitBranch,
        public bool $gitDetached,
        public bool $gitHasUpstream,
        public ?int $gitAhead,
        public ?int $gitBehind,
        public ?int $gitUncommitted,
        public ?int $gitUncommittedSinceTs,
        public ?int $gitLastCommitAtTs,
        public ?string $gitLastCommitSubject,
        public ?int $gitCommits7d,
        public ?int $gitCommits30d,
        public ?int $plainNewestMtimeTs,
        public ?int $fileCount,
        public bool $fileCountCapped,
        public ?string $manifestKind,
        public ?string $manifestName,
        public ?string $manifestDescription,
        public ?array $languages,
        public ?int $lastChangeAtTs,
        public ?string $materialFingerprint = null,
        public ?string $noteFingerprint = null,
        public ?array $plainFiles = null,
        public ?int $noteUncommittedCount = null,
    ) {
    }

    /**
     * A check that failed at one of its gates (or at a git command): the
     * facts are kept, the error is recorded, the next check is at the
     * interval.
     */
    public static function error(string $code): self
    {
        return new self(
            kind: null,
            missing: false,
            errorCode: $code,
            errorMessage: CheckErrors::sentence($code),
            fingerprint: null,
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
            plainNewestMtimeTs: null,
            fileCount: null,
            fileCountCapped: false,
            manifestKind: null,
            manifestName: null,
            manifestDescription: null,
            languages: null,
            lastChangeAtTs: null,
        );
    }

    /**
     * The project directory is absent (or no longer a directory): the
     * facts are kept, `missing` is set, no error, the next check is at
     * the interval.
     */
    public static function missing(): self
    {
        return new self(
            kind: null,
            missing: true,
            errorCode: null,
            errorMessage: null,
            fingerprint: null,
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
            plainNewestMtimeTs: null,
            fileCount: null,
            fileCountCapped: false,
            manifestKind: null,
            manifestName: null,
            manifestDescription: null,
            languages: null,
            lastChangeAtTs: null,
        );
    }
}
