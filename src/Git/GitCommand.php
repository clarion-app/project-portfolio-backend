<?php

namespace ClarionApp\ProjectPortfolio\Git;

/**
 * One allowlisted git call. Named constructors for exactly the allowlist; no generic constructor.
 * The constructors that take object ids validate them, so a bad id throws
 * `git_unsafe_command` before any command (or process) exists. `raw()` is
 * the allowlist probe seam the safety tests use to try a subcommand that is
 * not on the allowlist — the runner must refuse it before a process starts.
 *
 * Each named constructor records a kind and the exact (subcommand, arguments)
 * the command must have; `expectedArgs()` is null only for the `raw()` probe,
 * which is the only shape the runner may not launch.
 */
final class GitCommand
{
    private function __construct(
        private string $kind,
        private string $subcommand,
        private array $args,
    ) {
    }

    /** `rev-parse --path-format=absolute --show-toplevel --git-dir --git-common-dir`. */
    public static function revParse(): self
    {
        return new self('rev-parse', 'rev-parse', ['--path-format=absolute', '--show-toplevel', '--git-dir', '--git-common-dir']);
    }

    /** `count-objects -v` (only its `alternate:` lines are read). */
    public static function countObjects(): self
    {
        return new self('count-objects', 'count-objects', ['-v']);
    }

    /** `config --includes --name-only --get-regexp ^filter\.` (exit 1 = none). */
    public static function filterDrivers(): self
    {
        return new self('filter-drivers', 'config', ['--includes', '--name-only', '--get-regexp', '^filter\.']);
    }

    /** `status --porcelain=v2 --branch -z --ignore-submodules=all --no-renames --untracked-files=normal`. */
    public static function status(): self
    {
        return new self('status', 'status', ['--porcelain=v2', '--branch', '-z', '--ignore-submodules=all', '--no-renames', '--untracked-files=normal']);
    }

    /** `log -1 --no-show-signature --format=%H%x00%ct%x00%s`. */
    public static function lastCommit(): self
    {
        return new self('last-commit', 'log', ['-1', '--no-show-signature', '--format=%H%x00%ct%x00%s']);
    }

    /** `log -n 20 --no-show-signature --format=%s%x00`: the recent commit subjects, newest first. */
    public static function recentSubjects(): self
    {
        return new self('recent-subjects', 'log', ['-n', '20', '--no-show-signature', '--format=%s%x00']);
    }

    /** `rev-list --count --since-as-filter=<unix ts> HEAD` (git ≥ 2.37; the plain `--since` stops walking at the first commit older than the date, which undercounts a history whose committer dates are not monotonic — a backdated chain, a rebase, imported history). */
    public static function commitCount(int $sinceTs): self
    {
        return new self('commit-count', 'rev-list', ['--count', '--since-as-filter='.$sinceTs, 'HEAD']);
    }

    /** `ls-files -z --cached --others --exclude-standard -- . <exclusions>`. */
    public static function lsFiles(array $exclusions): self
    {
        return new self('ls-files', 'ls-files', array_merge(['-z', '--cached', '--others', '--exclude-standard', '--', '.'], $exclusions));
    }

    /** The plain-directory listing: `ls-files -z --others --exclude-standard -- . <exclusions>` (the temporary bare repository is the git dir). */
    public static function lsFilesPlain(array $exclusions): self
    {
        return new self('ls-files-plain', 'ls-files', array_merge(['-z', '--others', '--exclude-standard', '--', '.'], $exclusions));
    }

    /** `init --bare -q <tmp>` — the target must be in the system temp dir. */
    public static function initBare(string $target): self
    {
        return new self('init-bare', 'init', ['--bare', '-q', $target]);
    }

    /** `rev-parse --verify --quiet <oid>^{commit}` (exit 1 = the commit is not there). */
    public static function commitExists(string $oid): self
    {
        return new self('commit-exists', 'rev-parse', ['--verify', '--quiet', self::oid($oid).'^{commit}']);
    }

    /** `merge-base --is-ancestor <old> <head>` (exit 1 = not an ancestor). */
    public static function isAncestor(string $old, string $head): self
    {
        return new self('is-ancestor', 'merge-base', ['--is-ancestor', self::oid($old), self::oid($head)]);
    }

    /** `merge-base <old> <head>` (exit 1 = no common commit). */
    public static function mergeBase(string $old, string $head): self
    {
        return new self('merge-base', 'merge-base', [self::oid($old), self::oid($head)]);
    }

    /** `log -n 200 --no-show-signature --format=%s%x00 <from>..<head>` (or `<head>` when $from is null): newest first. */
    public static function rangeSubjects(?string $from, string $head): self
    {
        return new self('range-subjects', 'log', ['-n', '200', '--no-show-signature', '--format=%s%x00', self::range($from, $head)]);
    }

    /** `rev-list --count <from>..<head>` (or `<head>` when $from is null). */
    public static function rangeCount(?string $from, string $head): self
    {
        return new self('range-count', 'rev-list', ['--count', self::range($from, $head)]);
    }

    /** `diff --numstat -z --no-renames --no-ext-diff --no-textconv --no-color --ignore-submodules=all <from> <to>`. */
    public static function diffNumstat(string $from, string $to): self
    {
        return new self('diff-numstat', 'diff', [
            '--numstat', '-z', '--no-renames', '--no-ext-diff', '--no-textconv', '--no-color', '--ignore-submodules=all',
            self::oid($from), self::oid($to),
        ]);
    }

    /** The allowlist probe seam: an arbitrary subcommand the runner must refuse. */
    public static function raw(string $subcommand, array $args = []): self
    {
        return new self('raw', $subcommand, $args);
    }

    public function subcommand(): string
    {
        return $this->subcommand;
    }

    /** The arguments after the subcommand. */
    public function args(): array
    {
        return $this->args;
    }

    /** The `init --bare` call (the only call without `--git-dir`/`--work-tree`). */
    public function isBareInit(): bool
    {
        return $this->kind === 'init-bare';
    }

    /**
     * Exit 1 is an answer, not a failure: the filter enumeration (no filter
     * drivers) and the three probes (`commitExists`, `isAncestor`,
     * `mergeBase`). Any other non-zero exit is a failure.
     */
    public function exitOneIsAnswer(): bool
    {
        return in_array($this->kind, ['filter-drivers', 'commit-exists', 'is-ancestor', 'merge-base'], true);
    }

    /**
     * An object id: 40 or 64 lowercase hex digits. Anything else (an
     * option, a ref name, a range, a path) is refused before a command
     * exists, so it can never reach a process.
     */
    private static function oid(string $oid): string
    {
        if (preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $oid) !== 1) {
            throw GitFailure::unsafeCommand();
        }

        return $oid;
    }

    /** `<from>..<head>`, or `<head>` alone when $from is null; both object ids. */
    private static function range(?string $from, string $head): string
    {
        $head = self::oid($head);

        return $from === null ? $head : self::oid($from).'..'.$head;
    }

    /**
     * The exact (subcommand, …arguments) this command must have, or null when
     * the command is the `raw()` probe and may not be launched at all.
     *
     * @return list<string>|null
     */
    public function expectedArgs(): ?array
    {
        return $this->kind === 'raw' ? null : array_merge([$this->subcommand], $this->args);
    }
}
