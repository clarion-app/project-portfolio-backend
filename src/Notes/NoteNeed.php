<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one predicate for "this project is owed a change note on this node",
 * and when it may be written now.
 *
 * Owed: held here (a location row whose verdict is not `Superseded`), live,
 * neither paused nor missing, a starting point and a last-seen state that
 * are both set and differ, and a starting point of the project's kind.
 *
 * Hourly rule open: no live note of the project (whichever node wrote it)
 * was written in the last 60 minutes, and this node's `note_hour_from`
 * (set for a project moved here) is unset or at least 60 minutes ago. A
 * clock that moved backwards keeps the rule closed.
 *
 * Eligible now: owed, the hourly rule open, a failed attempt retried only
 * after the project's next check, and no attempt of it live.
 *
 * `candidates()` reads the same conditions in SQL, in the run's order:
 * never attempted first, then the least recently attempted, then the
 * longest waiting (the later of `note_owed_since` and the latest note's
 * `written_at` plus 60 minutes), then the project id. Its caller checks
 * every row again with `eligible()` under the lane lock.
 */
final class NoteNeed
{
    /** Rows read per page of candidates. */
    public const PAGE = 20;

    /** At most one note per project in this many seconds. */
    public const HOUR_SECONDS = 3600;

    public static function owed(Project $project, ?ProjectLocation $row, string $nodeId): bool
    {
        if ($row === null || $project->trashed() || $project->paused || $project->missing) {
            return false;
        }

        if (Holding::verdict($project, $row, $nodeId) === HoldingVerdict::Superseded) {
            return false;
        }

        return $row->note_base_fingerprint !== null
            && $row->note_seen_fingerprint !== null
            && $row->note_base_fingerprint !== $row->note_seen_fingerprint
            && $row->note_base_kind === $project->kind;
    }

    /** The hourly rule: open when no live note and no move-in anchor lies within the last 60 minutes. */
    public static function hourlyOpen(Project $project, ProjectLocation $row, CarbonInterface $now): bool
    {
        return self::hourlyOpenGiven($row, $now, self::latestWrittenAt((string) $project->id));
    }

    /**
     * The hourly rule with the project's latest live note already read
     * ($latestWrittenAt, null when it has none), so a reader that has the
     * note at hand makes no query of its own.
     */
    public static function hourlyOpenGiven(ProjectLocation $row, CarbonInterface $now, ?CarbonInterface $latestWrittenAt): bool
    {
        $hourAgo = self::hourBefore($now);

        if ($row->note_hour_from !== null && $row->note_hour_from->greaterThan($hourAgo)) {
            return false;
        }

        return $latestWrittenAt === null || ! $latestWrittenAt->greaterThan($hourAgo);
    }

    public static function eligible(Project $project, ?ProjectLocation $row, string $nodeId, CarbonInterface $now): bool
    {
        if (! self::owed($project, $row, $nodeId) || ! self::hourlyOpen($project, $row, $now)) {
            return false;
        }

        if ($row->note_failed_at !== null
            && ($row->last_checked_at === null || ! $row->last_checked_at->greaterThan($row->note_failed_at))) {
            return false;
        }

        return ! self::attemptLive($row, $now);
    }

    /** True while a note attempt of this location is within its lease. */
    public static function attemptLive(ProjectLocation $row, CarbonInterface $now): bool
    {
        return $row->note_attempt_id !== null
            && $row->note_attempted_at !== null
            && $row->note_attempted_at->greaterThan(self::leaseStart($now));
    }

    /** The `written_at` of the project's latest live note, or null when it has none. */
    public static function latestWrittenAt(string $projectId): ?CarbonInterface
    {
        $latest = ChangeNote::query()->where('project_id', $projectId)->max('written_at');

        return $latest === null ? null : Carbon::parse($latest);
    }

    /**
     * One page of this node's note candidates, in the run's order, with
     * their sort keys: `project_id`, `attempted` (0 never, 1 tried),
     * `attempted_at`, `waiting_since`. A project a pull holds (live
     * `pull_until`) is not a candidate: its directory may be changing.
     *
     * @return list<array{project_id: string, attempted: int, attempted_at: ?string, waiting_since: ?string}>
     */
    public static function candidates(string $nodeId, CarbonInterface $now, int $offset): array
    {
        $hourAgo = self::hourBefore($now);
        $latest = '(select max(n.written_at) from project_portfolio_change_notes n'
            .' where n.project_id = l.project_id and n.deleted_at is null)';
        $waiting = 'case when '.$latest.' is null then l.note_owed_since'
            .' when l.note_owed_since is null or '.self::plusHour($latest).' > l.note_owed_since then '.self::plusHour($latest)
            .' else l.note_owed_since end';

        return DB::table('project_portfolio_locations as l')
            ->join('project_portfolio_projects as p', static function ($join): void {
                $join->on('p.id', '=', 'l.project_id')->whereNull('p.deleted_at');
            })
            ->where('l.node_id', $nodeId)
            ->where(static fn ($q) => $q->whereNull('l.pull_until')->orWhere('l.pull_until', '<', $now))
            ->where('p.paused', false)
            ->where('p.missing', false)
            ->whereNotNull('l.note_base_fingerprint')
            ->whereNotNull('l.note_seen_fingerprint')
            ->whereColumn('l.note_base_fingerprint', '<>', 'l.note_seen_fingerprint')
            ->whereColumn('l.note_base_kind', '=', 'p.kind')
            ->where(static function ($q) use ($hourAgo): void {
                $q->whereNull('l.note_hour_from')->orWhere('l.note_hour_from', '<=', $hourAgo);
            })
            ->whereNotExists(static function ($q) use ($hourAgo): void {
                $q->selectRaw('1')
                    ->from('project_portfolio_change_notes as r')
                    ->whereColumn('r.project_id', 'l.project_id')
                    ->whereNull('r.deleted_at')
                    ->where('r.written_at', '>', $hourAgo);
            })
            ->where(static function ($q): void {
                $q->whereNull('l.note_failed_at')->orWhereColumn('l.last_checked_at', '>', 'l.note_failed_at');
            })
            ->where(static function ($q) use ($now): void {
                $q->whereNull('l.note_attempt_id')
                    ->orWhereNull('l.note_attempted_at')
                    ->orWhere('l.note_attempted_at', '<=', self::leaseStart($now));
            })
            ->selectRaw('l.project_id as project_id')
            ->selectRaw('case when l.note_attempted_at is null then 0 else 1 end as attempted')
            ->selectRaw('l.note_attempted_at as attempted_at')
            ->selectRaw('('.$waiting.') as waiting_since')
            ->orderByRaw('case when l.note_attempted_at is null then 0 else 1 end')
            ->orderBy('l.note_attempted_at')
            ->orderByRaw($waiting)
            ->orderBy('l.project_id')
            ->offset($offset)
            ->limit(self::PAGE)
            ->get()
            ->map(static fn ($row): array => [
                'project_id'    => (string) $row->project_id,
                'attempted'     => (int) $row->attempted,
                'attempted_at'  => $row->attempted_at === null ? null : (string) $row->attempted_at,
                'waiting_since' => $row->waiting_since === null ? null : (string) $row->waiting_since,
            ])
            ->all();
    }

    /** $expression (a datetime) plus 60 minutes, in this connection's SQL. */
    private static function plusHour(string $expression): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "datetime({$expression}, '+60 minutes')"
            : "date_add({$expression}, interval 60 minute)";
    }

    private static function hourBefore(CarbonInterface $now): CarbonInterface
    {
        return $now->copy()->subSeconds(self::HOUR_SECONDS);
    }

    private static function leaseStart(CarbonInterface $now): CarbonInterface
    {
        return $now->copy()->subSeconds(RequestBound::leaseSeconds());
    }
}
