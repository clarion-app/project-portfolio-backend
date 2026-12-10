<?php

namespace ClarionApp\ProjectPortfolio\Pull;

/**
 * What one pull attempt found, handed to `PullResultWriter::write()`:
 * the result code and the values of its sentence, the counts, whether a
 * fetch succeeded (so the fetch figures, the fetch time and the remote key
 * are stored), whether the branch or the tracking ref moved (so the scan
 * checks the project at once), and, for an interrupted update, the commits
 * it moved between. A released outcome is no result at all: the project
 * is no longer held here, so the lease is given back and nothing is
 * written.
 */
final class PullOutcome
{
    /**
     * @param array{n?: int, m?: int, names?: list<string>, op?: string, git?: string} $values
     */
    private function __construct(
        public readonly string $code,
        public readonly array $values = [],
        public readonly ?int $commits = null,
        public readonly ?int $ahead = null,
        public readonly ?int $behind = null,
        public readonly bool $fetched = false,
        public readonly ?string $remoteKey = null,
        public readonly bool $branchMoved = false,
        public readonly bool $trackingMoved = false,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly bool $released = false,
    ) {
    }

    /** No result: the project is no longer held here (moved away or removed). */
    public static function released(): self
    {
        return new self('stopped', released: true);
    }

    /**
     * A result decided before any fetch succeeded.
     *
     * @param array{n?: int, m?: int, names?: list<string>, op?: string, git?: string} $values
     */
    public static function of(string $code, array $values = [], ?string $remoteKey = null): self
    {
        return new self($code, $values, remoteKey: $remoteKey);
    }

    /**
     * A result decided after a successful fetch: the ahead/behind figures
     * are known and the fetch is recorded.
     *
     * @param array{n?: int, m?: int, names?: list<string>, op?: string, git?: string} $values
     */
    public static function afterFetch(
        string $code,
        array $values,
        int $ahead,
        int $behind,
        string $remoteKey,
        bool $trackingMoved,
        bool $branchMoved = false,
        ?int $commits = null,
    ): self {
        return new self(
            $code,
            $values,
            commits: $commits,
            ahead: $ahead,
            behind: $behind,
            fetched: true,
            remoteKey: $remoteKey,
            branchMoved: $branchMoved,
            trackingMoved: $trackingMoved,
        );
    }

    /** An update that was left half done: the mark is set and from/to are kept. */
    public static function interrupted(?string $from, ?string $to, bool $fetched = false, ?int $ahead = null, ?int $behind = null, ?string $remoteKey = null, bool $trackingMoved = false, bool $branchMoved = true): self
    {
        return new self(
            'interrupted',
            [],
            ahead: $ahead,
            behind: $behind,
            fetched: $fetched,
            remoteKey: $remoteKey,
            branchMoved: $branchMoved,
            trackingMoved: $trackingMoved,
            from: $from,
            to: $to,
        );
    }

    /**
     * The same outcome with another code and sentence values (the fetch
     * figures kept; after `pulled` the branch is no longer behind).
     */
    public function withCode(string $code, array $values = [], ?int $commits = null, bool $branchMoved = false): self
    {
        return new self(
            $code,
            $values,
            commits: $commits,
            ahead: $this->ahead,
            behind: $code === 'pulled' && $this->behind !== null ? 0 : $this->behind,
            fetched: $this->fetched,
            remoteKey: $this->remoteKey,
            branchMoved: $branchMoved || $this->branchMoved,
            trackingMoved: $this->trackingMoved,
        );
    }

    /** The stored message: the code's sentence with its values filled in. */
    public function message(): string
    {
        return PullReasons::message($this->code, $this->values);
    }
}
