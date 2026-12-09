<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Describe\DescriptionNeed;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Notes\NoteNeed;

/**
 * The node's one queue of model work: descriptions and change notes in a
 * single order.
 *
 * Each source gives pages of candidates already in this order (in SQL),
 * and they are merged by the same keys:
 *
 * 1. a never-described project's description first;
 * 2. never attempted before attempted, then the least recently attempted;
 * 3. the longest waiting (a description: since the location was created,
 *    or since its last description; a note: since the later of when it
 *    became owed and an hour after the latest note);
 * 4. the project id, then a description before a note.
 *
 * Every candidate is checked again with its own `eligible()` and with the
 * caller's $accept (the run's skipped owners) before it is taken. Called
 * under the lane lock by the claim, and by the dispatcher to decide whether
 * a run has anything to do.
 */
final class WorkQueue
{
    public const DESCRIPTION = 'description';

    public const NOTE = 'note';

    /**
     * The first eligible piece of work, in the run's order, that $accept
     * takes, as kind, project and location; null when there is none.
     *
     * @param callable(Project, ProjectLocation): bool $accept
     * @return array{kind: string, project: Project, row: ProjectLocation}|null
     */
    public static function firstCandidate(string $nodeId, CarbonInterface $now, callable $accept): ?array
    {
        $descriptions = self::source(
            static fn (int $offset): array => DescriptionNeed::candidates($nodeId, $now, $offset),
            DescriptionNeed::PAGE,
            self::DESCRIPTION,
        );
        $notes = self::source(
            static fn (int $offset): array => NoteNeed::candidates($nodeId, $now, $offset),
            NoteNeed::PAGE,
            self::NOTE,
        );

        while ($descriptions->valid() || $notes->valid()) {
            if (! $notes->valid()
                || ($descriptions->valid() && self::compare($descriptions->current(), $notes->current()) <= 0)) {
                $candidate = $descriptions->current();
                $descriptions->next();
            } else {
                $candidate = $notes->current();
                $notes->next();
            }

            $taken = self::take($candidate, $nodeId, $now, $accept);
            if ($taken !== null) {
                return $taken;
            }
        }

        return null;
    }

    /**
     * The candidates of one source, page after page, each with its full
     * sort key.
     *
     * @param callable(int): list<array<string, mixed>> $page
     * @return \Generator<int, array{kind: string, project_id: string, key: list<int|string>}>
     */
    private static function source(callable $page, int $size, string $kind): \Generator
    {
        for ($offset = 0; ; $offset += $size) {
            $rows = $page($offset);

            foreach ($rows as $row) {
                yield [
                    'kind'       => $kind,
                    'project_id' => $row['project_id'],
                    'key'        => [
                        (int) ($row['never_described'] ?? 1),
                        (int) $row['attempted'],
                        (string) ($row['attempted_at'] ?? ''),
                        (string) ($row['waiting_since'] ?? ''),
                        $row['project_id'],
                        $kind === self::DESCRIPTION ? 0 : 1,
                    ],
                ];
            }

            if (count($rows) < $size) {
                return;
            }
        }
    }

    /** @param array{key: list<int|string>} $a @param array{key: list<int|string>} $b */
    private static function compare(array $a, array $b): int
    {
        foreach ($a['key'] as $i => $value) {
            $other = $b['key'][$i];
            $order = is_int($value) && is_int($other) ? $value <=> $other : strcmp((string) $value, (string) $other);
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    /**
     * @param array{kind: string, project_id: string} $candidate
     * @param callable(Project, ProjectLocation): bool $accept
     * @return array{kind: string, project: Project, row: ProjectLocation}|null
     */
    private static function take(array $candidate, string $nodeId, CarbonInterface $now, callable $accept): ?array
    {
        $project = Project::query()->where('id', $candidate['project_id'])->first();
        $row = ProjectLocation::query()
            ->where('node_id', $nodeId)
            ->where('project_id', $candidate['project_id'])
            ->first();

        if ($project === null || $row === null) {
            return null;
        }

        $eligible = $candidate['kind'] === self::DESCRIPTION
            ? DescriptionNeed::eligible($project, $row, $nodeId, $now)
            : NoteNeed::eligible($project, $row, $nodeId, $now);

        if (! $eligible || ! $accept($project, $row)) {
            return null;
        }

        return ['kind' => $candidate['kind'], 'project' => $project, 'row' => $row];
    }
}
