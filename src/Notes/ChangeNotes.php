<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one way change notes are read for people: only the notes of a live
 * project of the given owner, never a deleted note. A removed project's
 * notes are hidden on every node as soon as its removal arrives.
 *
 * - `latestFor()`: the newest note of each of several projects, in one
 *   query; kept on the HTTP request, so a listing makes one note query;
 * - `page()`: one project's notes, newest first by (`written_at`, `id`),
 *   20 at a time, with an opaque cursor for the next page.
 *
 * Those readers are read-only. The describe sweep's two local clean-ups
 * live here too, each bounded per call and publishing nothing:
 *
 * - `pruneTrashed()`: marks deleted, on this node only, the notes of
 *   projects that are removed (trashed); the notes of a project this node
 *   has not received yet are left alone, since a note can arrive first;
 * - `pruneListings()`: deletes this node's plain starting listings whose
 *   location row is gone.
 */
final class ChangeNotes
{
    public const PAGE = 20;

    public const INVALID_CURSOR = 'invalid_cursor';

    public const INVALID_CURSOR_MESSAGE = 'That page of change notes could not be found. Reload the project.';

    /** Rows each clean-up touches at most per call. */
    public const PRUNE_BATCH = 500;

    private const ATTRIBUTE = 'project-portfolio.latest-change-notes';

    private const TABLE = 'project_portfolio_change_notes';

    /** @return Builder<ChangeNote> */
    public static function visibleTo(string $userId): Builder
    {
        return ChangeNote::query()
            ->select(self::TABLE.'.*')
            ->join('project_portfolio_projects as visible_project', static function ($join) use ($userId): void {
                $join->on('visible_project.id', '=', self::TABLE.'.project_id')
                    ->where('visible_project.user_id', '=', $userId)
                    ->whereNull('visible_project.deleted_at');
            });
    }

    /**
     * The newest visible note of each of $projectIds, keyed by project id.
     *
     * @param list<string> $projectIds
     * @return array<string, ChangeNote>
     */
    public static function latestFor(string $userId, array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $notes = self::visibleTo($userId)
            ->whereIn(self::TABLE.'.project_id', $projectIds)
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')
                    ->from(self::TABLE.' as newer')
                    ->whereColumn('newer.project_id', self::TABLE.'.project_id')
                    ->whereNull('newer.deleted_at')
                    ->where(static function ($q): void {
                        $q->whereColumn('newer.written_at', '>', self::TABLE.'.written_at')
                            ->orWhere(static function ($q): void {
                                $q->whereColumn('newer.written_at', '=', self::TABLE.'.written_at')
                                    ->whereColumn('newer.id', '>', self::TABLE.'.id');
                            });
                    });
            })
            ->get();

        $latest = [];
        foreach ($notes as $note) {
            $latest[(string) $note->project_id] = $note;
        }

        return $latest;
    }

    /** Read the newest note of each of $projects once for this HTTP request. */
    public static function preload(Request $request, string $userId, iterable $projects): void
    {
        $ids = [];
        foreach ($projects as $project) {
            $ids[] = (string) $project->id;
        }

        $request->attributes->set(self::ATTRIBUTE, ['user' => $userId, 'notes' => self::latestFor($userId, $ids), 'ids' => array_flip($ids)]);
    }

    /** The newest visible note of $project, from this request's preload when it covers it. */
    public static function latestOf(Request $request, Project $project): ?ChangeNote
    {
        $userId = (string) $project->user_id;
        $preloaded = $request->attributes->get(self::ATTRIBUTE);
        if (is_array($preloaded) && $preloaded['user'] === $userId && isset($preloaded['ids'][(string) $project->id])) {
            return $preloaded['notes'][(string) $project->id] ?? null;
        }

        return self::latestFor($userId, [(string) $project->id])[(string) $project->id] ?? null;
    }

    /**
     * One page of $project's visible notes, newest first, before $cursor;
     * null when the cursor is not one this endpoint gave.
     *
     * @return array{notes: list<ChangeNote>, next_cursor: ?string}|null
     */
    public static function page(Project $project, ?string $cursor): ?array
    {
        $query = self::visibleTo((string) $project->user_id)
            ->where(self::TABLE.'.project_id', (string) $project->id);

        if ($cursor !== null) {
            $before = self::decodeCursor($cursor);
            if ($before === null) {
                return null;
            }
            [$writtenAt, $id] = $before;
            $query->where(static function ($q) use ($writtenAt, $id): void {
                $q->where(self::TABLE.'.written_at', '<', $writtenAt)
                    ->orWhere(static function ($q) use ($writtenAt, $id): void {
                        $q->where(self::TABLE.'.written_at', '=', $writtenAt)
                            ->where(self::TABLE.'.id', '<', $id);
                    });
            });
        }

        $notes = $query
            ->orderByDesc(self::TABLE.'.written_at')
            ->orderByDesc(self::TABLE.'.id')
            ->limit(self::PAGE + 1)
            ->get()
            ->all();

        $next = null;
        if (count($notes) > self::PAGE) {
            $notes = array_slice($notes, 0, self::PAGE);
            $last = $notes[self::PAGE - 1];
            $next = self::encodeCursor($last->written_at, (string) $last->id);
        }

        return ['notes' => $notes, 'next_cursor' => $next];
    }

    /**
     * Set `deleted_at` on at most 500 live notes whose project is trashed.
     * A plain query: no model event fires, so nothing is published (every
     * node sweeps its own copy). Returns how many were marked.
     */
    public static function pruneTrashed(CarbonInterface $now): int
    {
        $ids = DB::table(self::TABLE.' as n')
            ->join('project_portfolio_projects as p', 'p.id', '=', 'n.project_id')
            ->whereNotNull('p.deleted_at')
            ->whereNull('n.deleted_at')
            ->orderBy('n.id')
            ->limit(self::PRUNE_BATCH)
            ->pluck('n.id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        return DB::table(self::TABLE)
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->update(['deleted_at' => $now->copy()->utc()->format('Y-m-d H:i:s')]);
    }

    /**
     * Delete at most 500 of $nodeId's starting listings that have no
     * location row on the node. Returns how many were deleted.
     */
    public static function pruneListings(string $nodeId): int
    {
        $projectIds = DB::table('project_portfolio_note_listings as n')
            ->where('n.node_id', $nodeId)
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')
                    ->from('project_portfolio_locations as l')
                    ->whereColumn('l.node_id', 'n.node_id')
                    ->whereColumn('l.project_id', 'n.project_id');
            })
            ->orderBy('n.project_id')
            ->limit(self::PRUNE_BATCH)
            ->pluck('n.project_id')
            ->all();

        if ($projectIds === []) {
            return 0;
        }

        return DB::table('project_portfolio_note_listings')
            ->where('node_id', $nodeId)
            ->whereIn('project_id', $projectIds)
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')
                    ->from('project_portfolio_locations as l')
                    ->whereColumn('l.node_id', 'project_portfolio_note_listings.node_id')
                    ->whereColumn('l.project_id', 'project_portfolio_note_listings.project_id');
            })
            ->delete();
    }

    private static function encodeCursor(CarbonInterface $writtenAt, string $id): string
    {
        return base64_encode($writtenAt->format('Y-m-d H:i:s').'|'.$id);
    }

    /** @return array{0: CarbonInterface, 1: string}|null */
    private static function decodeCursor(string $cursor): ?array
    {
        $raw = base64_decode($cursor, true);
        if (! is_string($raw)) {
            return null;
        }

        $parts = explode('|', $raw);
        if (count($parts) !== 2 || ! Str::isUuid($parts[1])) {
            return null;
        }

        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $parts[0], new \DateTimeZone('UTC'));
        if ($at === false || $at->format('Y-m-d H:i:s') !== $parts[0]) {
            return null;
        }

        return [Carbon::instance($at), strtolower($parts[1])];
    }
}
