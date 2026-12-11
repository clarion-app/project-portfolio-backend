<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\ProjectPortfolio\Analysis\AnalysisModelState;
use ClarionApp\ProjectPortfolio\Describe\DescriptionContext;
use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;

/**
 * Whether a project's change note is pending, and why, derived on read.
 *
 * Only on the node that holds the project: pending when it has been
 * checked successfully, a note is owed (`NoteNeed::owed()`) and the hourly
 * rule is open. A note waiting only for the hourly rule is not pending;
 * neither is one of a paused or missing project. The reason is the first
 * that applies: assistant unavailable, no model, server gone, limits zero,
 * in progress, last failed (its stored sentence), server back-off, daily
 * limit, waiting.
 */
final class NoteState
{
    public const SENTENCES = [
        'assistant_unavailable' => 'The assistant is not installed on this node, so change notes cannot be written here.',
        'no_model'              => 'No analysis model is chosen on this node. Choose one in the portfolio\'s Settings.',
        'server_gone'           => 'The chosen model server no longer exists on this node. Choose another in the portfolio\'s Settings.',
        'limits_zero'           => 'Model work is turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen.',
        'in_progress'           => 'A change note is being written now.',
        'server_backoff'        => 'The chosen model server failed recently. Change notes resume after a short pause.',
        'daily_limit'           => 'This node has made its daily number of model requests. Change notes continue as the count drops.',
        'waiting'               => 'Waiting for its turn. Model requests are made one at a time, a limited number each minute.',
    ];

    /**
     * @param ProjectLocation|null $heldRow this node's location row when it holds the project, else null
     * @param ChangeNote|null $latestNote the project's newest live note as its owner reads it, else null
     * @return array{pending: bool, reason: array<string, string>|null}
     */
    public static function of(Project $project, ?ProjectLocation $heldRow, DescriptionContext $context, ?ChangeNote $latestNote): array
    {
        if ($heldRow === null || $heldRow->last_success_at === null || $context->nodeId === null
            || ! NoteNeed::owed($project, $heldRow, $context->nodeId)
            || ! NoteNeed::hourlyOpenGiven($heldRow, $context->now, $latestNote?->written_at)) {
            return ['pending' => false, 'reason' => null];
        }

        return ['pending' => true, 'reason' => self::reason($heldRow, $context)];
    }

    /** @return array{code: string, message: string} */
    private static function reason(ProjectLocation $row, DescriptionContext $context): array
    {
        $code = match ($context->setting->kind) {
            AnalysisModelState::UNAVAILABLE => 'assistant_unavailable',
            AnalysisModelState::UNSET       => 'no_model',
            AnalysisModelState::SERVER_GONE => 'server_gone',
            default                         => null,
        };
        if ($code !== null) {
            return self::sentence($code);
        }

        if ($context->limitsZero()) {
            return self::sentence('limits_zero');
        }

        if (NoteNeed::attemptLive($row, $context->now)) {
            return self::sentence('in_progress');
        }

        if ($row->note_failed_at !== null) {
            return ['code' => 'last_failed', 'message' => (string) $row->note_reason];
        }

        if ($context->backingOff()) {
            return self::sentence('server_backoff');
        }

        if ($context->dailyLimitReached()) {
            return self::sentence('daily_limit');
        }

        return self::sentence('waiting');
    }

    /** @return array{code: string, message: string} */
    private static function sentence(string $code): array
    {
        return ['code' => $code, 'message' => self::SENTENCES[$code]];
    }
}
