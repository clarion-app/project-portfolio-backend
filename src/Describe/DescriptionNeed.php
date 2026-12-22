<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use Illuminate\Support\Facades\DB;

/**
 * The one predicate for "this project needs a description on this node",
 * and when it may be described now.
 *
 * Needs a description: held here (a location row whose verdict is not
 * `Superseded`), live, neither paused nor missing, something to describe
 * (`material_fingerprint` set by the scan), and no description yet or one
 * written from other material. The analysis model is not part of it.
 *
 * Eligible now: needs one, and
 * - at most one new description an hour, by the shared `description_at`;
 * - a failed attempt is retried only after the project's next check;
 * - no attempt of it is live.
 *
 * `candidates()` reads the same conditions in SQL, in the run's order:
 * never described first, then the least recently attempted, then the
 * longest waiting, then the project id, with those sort keys, so
 * `Analysis\WorkQueue` can merge them with the change-note candidates. It
 * checks every row again with `eligible()` under the lane lock.
 */
final class DescriptionNeed
{
    /** Rows read per page of candidates. */
    public const PAGE = 20;

    private const HOUR_SECONDS = 3600;

    public static function needs(Project $project, ?ProjectLocation $row, string $nodeId): bool
    {
        if ($row === null || $project->trashed() || $project->paused || $project->missing) {
            return false;
        }

        if (Holding::verdict($project, $row, $nodeId) === HoldingVerdict::Superseded) {
            return false;
        }

        if ($row->material_fingerprint === null) {
            return false;
        }

        return $project->description === null
            || $project->description_fingerprint !== $row->material_fingerprint;
    }

    public static function eligible(Project $project, ?ProjectLocation $row, string $nodeId, CarbonInterface $now): bool
    {
        if (! self::needs($project, $row, $nodeId)) {
            return false;
        }

        if ($project->description_at !== null && $project->description_at->greaterThan(self::hourBefore($now))) {
            return false;
        }

        if ($row->describe_failed_at !== null
            && ($row->last_checked_at === null || ! $row->last_checked_at->greaterThan($row->describe_failed_at))) {
            return false;
        }

        return ! self::attemptLive($row, $now);
    }

    /** True while an attempt of this location is within its lease. */
    public static function attemptLive(ProjectLocation $row, CarbonInterface $now): bool
    {
        return $row->describe_attempt_id !== null
            && $row->describe_attempted_at !== null
            && $row->describe_attempted_at->greaterThan(self::leaseStart($now));
    }

    /** When a project described at $describedAt may be described again. */
    public static function eligibleAt(CarbonInterface $describedAt): CarbonInterface
    {
        return $describedAt->copy()->addSeconds(self::HOUR_SECONDS);
    }

    /**
     * One page of this node's description candidates, in the run's order,
     * with their sort keys: `project_id`, `never_described` (0 never
     * described, 1 described), `attempted` (0 never, 1 tried),
     * `attempted_at`, `waiting_since`. A project a pull holds (live
     * `pull_until`) is not a candidate: its directory may be changing.
     *
     * @return list<array{project_id: string, never_described: int, attempted: int, attempted_at: ?string, waiting_since: ?string}>
     */
    public static function candidates(string $nodeId, CarbonInterface $now, int $offset): array
    {
        $waiting = 'case when p.description is null then l.created_at else p.description_at end';

        return DB::table('project_portfolio_locations as l')
            ->join('project_portfolio_projects as p', static function ($join): void {
                $join->on('p.id', '=', 'l.project_id')->whereNull('p.deleted_at');
            })
            ->where('l.node_id', $nodeId)
            ->where(static fn ($q) => $q->whereNull('l.pull_until')->orWhere('l.pull_until', '<', $now))
            ->where('p.paused', false)
            ->where('p.missing', false)
            ->whereNotNull('l.material_fingerprint')
            ->where(static function ($q): void {
                $q->whereNull('p.description')
                    ->orWhereNull('p.description_fingerprint')
                    ->orWhereColumn('p.description_fingerprint', '<>', 'l.material_fingerprint');
            })
            ->where(static function ($q) use ($now): void {
                $q->whereNull('p.description_at')->orWhere('p.description_at', '<=', self::hourBefore($now));
            })
            ->where(static function ($q): void {
                $q->whereNull('l.describe_failed_at')->orWhereColumn('l.last_checked_at', '>', 'l.describe_failed_at');
            })
            ->where(static function ($q) use ($now): void {
                $q->whereNull('l.describe_attempt_id')
                    ->orWhereNull('l.describe_attempted_at')
                    ->orWhere('l.describe_attempted_at', '<=', self::leaseStart($now));
            })
            ->selectRaw('l.project_id as project_id')
            ->selectRaw('case when p.description is null then 0 else 1 end as never_described')
            ->selectRaw('case when l.describe_attempted_at is null then 0 else 1 end as attempted')
            ->selectRaw('l.describe_attempted_at as attempted_at')
            ->selectRaw('('.$waiting.') as waiting_since')
            ->orderByRaw('case when p.description is null then 0 else 1 end')
            ->orderByRaw('case when l.describe_attempted_at is null then 0 else 1 end')
            ->orderBy('l.describe_attempted_at')
            ->orderByRaw($waiting)
            ->orderBy('l.project_id')
            ->offset($offset)
            ->limit(self::PAGE)
            ->get()
            ->map(static fn ($row): array => [
                'project_id'      => (string) $row->project_id,
                'never_described' => (int) $row->never_described,
                'attempted'       => (int) $row->attempted,
                'attempted_at'    => $row->attempted_at === null ? null : (string) $row->attempted_at,
                'waiting_since'   => $row->waiting_since === null ? null : (string) $row->waiting_since,
            ])
            ->all();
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
