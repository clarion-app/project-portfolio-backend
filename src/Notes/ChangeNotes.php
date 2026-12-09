<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
 * Read-only.
 */
final class ChangeNotes
{
    public const PAGE = 20;

    public const INVALID_CURSOR = 'invalid_cursor';

    public const INVALID_CURSOR_MESSAGE = 'That page of change notes could not be found. Reload the project.';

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
