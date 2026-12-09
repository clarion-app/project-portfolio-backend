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
 * - at most one new description a day, by the shared `description_at`;
 * - a failed attempt is retried only after the project's next check;
 * - no attempt of it is live.
 *
 * `candidates()` reads the same conditions in SQL, in the run's order:
 * never described first, then the least recently attempted, then the
 * longest waiting, then the project id. Its callers check every row again
 * with `eligible()` under their locks.
 */
final class DescriptionNeed
{
    /** Rows read per page of candidates. */
    private const PAGE = 20;

    private const DAY_SECONDS = 86400;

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

        if ($project->description_at !== null && $project->description_at->greaterThan(self::dayBefore($now))) {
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
        return $describedAt->copy()->addSeconds(self::DAY_SECONDS);
    }

    /**
     * The first eligible project, in the run's order, that $accept takes
     * (the caller's own checks: the verdict and the run's skipped owners),
     * as [project, location]; null when there is none.
     *
     * @param callable(Project, ProjectLocation): bool $accept
     * @return array{0: Project, 1: ProjectLocation}|null
     */
    public static function firstCandidate(string $nodeId, CarbonInterface $now, callable $accept): ?array
    {
        for ($offset = 0; ; $offset += self::PAGE) {
            $ids = self::candidateIds($nodeId, $now, $offset);

            foreach ($ids as $projectId) {
                $project = Project::query()->where('id', $projectId)->first();
                $row = ProjectLocation::query()
                    ->where('node_id', $nodeId)
                    ->where('project_id', $projectId)
                    ->first();

                if ($project === null || $row === null) {
                    continue;
                }

                if (self::eligible($project, $row, $nodeId, $now) && $accept($project, $row)) {
                    return [$project, $row];
                }
            }

            if (count($ids) < self::PAGE) {
                return null;
            }
        }
    }

    /**
     * One page of this node's candidate project ids, in the run's order.
     *
     * @return list<string>
     */
    private static function candidateIds(string $nodeId, CarbonInterface $now, int $offset): array
    {
        return DB::table('project_portfolio_locations as l')
            ->join('project_portfolio_projects as p', static function ($join): void {
                $join->on('p.id', '=', 'l.project_id')->whereNull('p.deleted_at');
            })
            ->where('l.node_id', $nodeId)
            ->where('p.paused', false)
            ->where('p.missing', false)
            ->whereNotNull('l.material_fingerprint')
            ->where(static function ($q): void {
                $q->whereNull('p.description')
                    ->orWhereNull('p.description_fingerprint')
                    ->orWhereColumn('p.description_fingerprint', '<>', 'l.material_fingerprint');
            })
            ->where(static function ($q) use ($now): void {
                $q->whereNull('p.description_at')->orWhere('p.description_at', '<=', self::dayBefore($now));
            })
            ->where(static function ($q): void {
                $q->whereNull('l.describe_failed_at')->orWhereColumn('l.last_checked_at', '>', 'l.describe_failed_at');
            })
            ->where(static function ($q) use ($now): void {
                $q->whereNull('l.describe_attempt_id')
                    ->orWhereNull('l.describe_attempted_at')
                    ->orWhere('l.describe_attempted_at', '<=', self::leaseStart($now));
            })
            ->orderByRaw('CASE WHEN p.description IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN l.describe_attempted_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('l.describe_attempted_at')
            ->orderByRaw('CASE WHEN p.description IS NULL THEN l.created_at ELSE p.description_at END')
            ->orderBy('l.project_id')
            ->offset($offset)
            ->limit(self::PAGE)
            ->pluck('l.project_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
    }

    private static function dayBefore(CarbonInterface $now): CarbonInterface
    {
        return $now->copy()->subSeconds(self::DAY_SECONDS);
    }

    private static function leaseStart(CarbonInterface $now): CarbonInterface
    {
        return $now->copy()->subSeconds(RequestBound::leaseSeconds());
    }
}
