<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\ProjectPortfolio\Analysis\AnalysisModelState;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;

/**
 * Whether a project's summary is pending, and why, derived on read
 * (nothing stores "pending").
 *
 * Not held here: pending when it has no description and is neither paused
 * nor missing; no reason.
 *
 * Held here: not pending when paused or missing, never successfully
 * checked, with nothing to describe, or described from the current
 * material. Otherwise pending, with the first reason that applies:
 * assistant unavailable, no model, server gone, limits zero, in progress,
 * last failed (its stored sentence), server back-off, once an hour (with
 * `eligible_at`), daily limit, waiting.
 */
final class DescriptionState
{
    public const SENTENCES = [
        'assistant_unavailable' => 'The assistant is not installed on this node, so descriptions cannot be written here.',
        'no_model'              => 'No analysis model is chosen on this node. Choose one in the portfolio\'s Settings.',
        'server_gone'           => 'The chosen model server no longer exists on this node. Choose another in the portfolio\'s Settings.',
        'limits_zero'           => 'Descriptions are turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen.',
        'in_progress'           => 'A description is being written now.',
        'server_backoff'        => 'The chosen model server failed recently. Descriptions resume after a short pause.',
        'once_an_hour'            => 'A project gets at most one new description an hour.',
        'daily_limit'           => 'This node has made its daily number of model requests. Descriptions continue as the count drops.',
        'waiting'               => 'Waiting for its turn. Model requests are made one at a time, a limited number each minute.',
    ];

    /**
     * @param ProjectLocation|null $heldRow this node's location row when it holds the project, else null
     * @return array{pending: bool, reason: array<string, string>|null}
     */
    public static function of(Project $project, ?ProjectLocation $heldRow, DescriptionContext $context): array
    {
        if ($heldRow === null) {
            return [
                'pending' => $project->description === null && ! $project->paused && ! $project->missing,
                'reason'  => null,
            ];
        }

        // The scan has not decided yet, or the one predicate says no need.
        if ($heldRow->last_success_at === null || $context->nodeId === null
            || ! DescriptionNeed::needs($project, $heldRow, $context->nodeId)) {
            return ['pending' => false, 'reason' => null];
        }

        return ['pending' => true, 'reason' => self::reason($project, $heldRow, $context)];
    }

    /** @return array<string, string> */
    private static function reason(Project $project, ProjectLocation $row, DescriptionContext $context): array
    {
        $now = $context->now;

        $code = match ($context->setting->kind) {
            AnalysisModelState::UNAVAILABLE => 'assistant_unavailable',
            AnalysisModelState::UNSET       => 'no_model',
            AnalysisModelState::SERVER_GONE => 'server_gone',
            default       => null,
        };
        if ($code !== null) {
            return self::sentence($code);
        }

        if ($context->limitsZero()) {
            return self::sentence('limits_zero');
        }

        if (DescriptionNeed::attemptLive($row, $now)) {
            return self::sentence('in_progress');
        }

        if ($row->describe_failed_at !== null) {
            return ['code' => 'last_failed', 'message' => (string) $row->describe_reason];
        }

        if ($context->backingOff()) {
            return self::sentence('server_backoff');
        }

        if ($project->description_at !== null) {
            $eligibleAt = DescriptionNeed::eligibleAt($project->description_at);
            if ($eligibleAt->greaterThan($now)) {
                return self::sentence('once_an_hour') + ['eligible_at' => $eligibleAt->toIso8601String()];
            }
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
