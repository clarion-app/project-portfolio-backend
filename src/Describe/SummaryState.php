<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Notes\NoteState;

/**
 * A project's "summary pending", derived on read: its description is
 * pending (`DescriptionState`, unchanged) or, on the node that holds it,
 * its change note is pending (`NoteState`).
 *
 * The reason is whichever pending reason comes first in this order, the
 * description's on a tie: assistant unavailable, no model, server gone,
 * limits zero, in progress, last failed, server back-off, once an hour,
 * daily limit, waiting. Not held here: the description's rule alone.
 */
final class SummaryState
{
    private const PRECEDENCE = [
        'assistant_unavailable',
        'no_model',
        'server_gone',
        'limits_zero',
        'in_progress',
        'last_failed',
        'server_backoff',
        'once_an_hour',
        'daily_limit',
        'waiting',
    ];

    /**
     * @param ProjectLocation|null $heldRow this node's location row when it holds the project, else null
     * @param ChangeNote|null $latestNote the project's newest live note (the one the resource shows), else null
     * @return array{pending: bool, reason: array<string, string>|null}
     */
    public static function of(Project $project, ?ProjectLocation $heldRow, DescriptionContext $context, ?ChangeNote $latestNote): array
    {
        $description = DescriptionState::of($project, $heldRow, $context);
        if ($heldRow === null) {
            return $description;
        }

        $note = NoteState::of($project, $heldRow, $context, $latestNote);
        if (! $note['pending']) {
            return $description;
        }
        if (! $description['pending'] || $description['reason'] === null) {
            return $note;
        }

        return self::rank($description['reason']) <= self::rank($note['reason'])
            ? $description
            : $note;
    }

    /** @param array<string, string>|null $reason */
    private static function rank(?array $reason): int
    {
        $at = array_search($reason['code'] ?? null, self::PRECEDENCE, true);

        return $at === false ? count(self::PRECEDENCE) : $at;
    }
}
