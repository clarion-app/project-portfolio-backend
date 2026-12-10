<?php

namespace ClarionApp\ProjectPortfolio\Pull;

/**
 * The node's pull settings, read from configuration on every call (so a
 * change to the node switch takes effect at the next sweep, job, action
 * or resource without a restart).
 */
final class PullSettings
{
    /** The shortest interval between two scheduled pulls of one project. */
    public const INTERVAL_FLOOR_MINUTES = 60;

    /**
     * The node switch: off only for a false-like value (`false`, "false",
     * "0", "off", "no", case-insensitive); anything else, null included,
     * is on.
     */
    public static function nodeEnabled(): bool
    {
        return self::flag(config('project-portfolio.pull_enabled', true));
    }

    /** The interval in minutes, never below the 60-minute floor. */
    public static function intervalMinutes(): int
    {
        $value = filter_var(config('project-portfolio.pull_interval_minutes', 60), FILTER_VALIDATE_INT);
        $minutes = $value === false ? self::INTERVAL_FLOOR_MINUTES : (int) $value;

        return max(self::INTERVAL_FLOOR_MINUTES, $minutes);
    }

    public static function fetchSeconds(): int
    {
        return (int) config('project-portfolio.pull_fetch_seconds', 40);
    }

    public static function updateSeconds(): int
    {
        return (int) config('project-portfolio.pull_update_seconds', 15);
    }

    public static function pullSeconds(): int
    {
        return (int) config('project-portfolio.pull_seconds', 55);
    }

    public static function consistencySeconds(): int
    {
        return (int) config('project-portfolio.pull_consistency_seconds', 10);
    }

    public static function claimSeconds(): int
    {
        return (int) config('project-portfolio.pull_claim_seconds', 120);
    }

    public static function queuedPendingSeconds(): int
    {
        return (int) config('project-portfolio.pull_queued_pending_seconds', 180);
    }

    public static function perRun(): int
    {
        return (int) config('project-portfolio.pull_per_run', 20);
    }

    public static function inFlight(): int
    {
        return (int) config('project-portfolio.pull_in_flight', 6);
    }

    public static function backoffCapMinutes(): int
    {
        return (int) config('project-portfolio.pull_backoff_cap_minutes', 1440);
    }

    /** The job's own timeout: above the worst case of one pull (fetch, update, consistency check, write). */
    public static function jobTimeout(): int
    {
        return self::pullSeconds() + 30;
    }

    /** Whether a pull passes the worker's ssh agent socket to ssh. */
    public static function useSshAgent(): bool
    {
        return self::flag(config('project-portfolio.pull_use_ssh_agent', true));
    }

    /**
     * The account home a pull uses for its credential helpers and ssh:
     * `pull_home`, or the worker account's own home from its passwd entry.
     */
    public static function home(): string
    {
        $configured = config('project-portfolio.pull_home');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $entry = posix_getpwuid(posix_geteuid());
            if (is_array($entry) && is_string($entry['dir'] ?? null) && $entry['dir'] !== '') {
                return $entry['dir'];
            }
        }

        return (string) (getenv('HOME') ?: '/');
    }

    private static function flag(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false;
    }
}
