<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Settings\EffectiveSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;

/**
 * The Project resource's `pull` object, derived on read from the record,
 * the location row held on this node and the node settings in effect (a
 * request passes its one snapshot). It writes nothing, and makes no query
 * when given a snapshot.
 */
final class PullState
{
    /** The sentences of the states that are not a stored result. */
    private const STATE_SENTENCES = [
        'off_node' => 'Pulling is turned off on this node. It can be turned on under Pulling on the Portfolio settings screen.',
        'off'      => 'Pulling is switched off for this project on this node.',
        'paused'   => 'Not pulled while the project is paused.',
        'missing'  => 'Not pulled while the directory is missing.',
        'queued'   => 'A pull is waiting to start.',
        'pulling'  => 'Pulling now.',
        'never'    => 'Not pulled yet. The first pull is due within the pull interval.',
    ];

    /** The states in which Pull now is not offered. */
    private const NO_PULL_NOW = ['off_node', 'paused', 'missing', 'off', 'pulling', 'queued'];

    /**
     * The `pull` object (its keys in the API's order), or null when the
     * project is not held here ($heldRow null) or is not a git repository.
     *
     * @return array<string, mixed>|null
     */
    public static function of(Project $project, ?ProjectLocation $heldRow, CarbonInterface $now, ?EffectiveSettings $settings = null): ?array
    {
        if ($heldRow === null || $project->kind !== 'git') {
            return null;
        }

        $settings ??= NodeSettings::current();
        $row = $heldRow;
        $nodeEnabled = $settings->pullEnabled;
        $enabled = (bool) $row->pull_enabled;
        $state = self::state($project, $row, $nodeEnabled, $enabled, $now);
        // When the project is next due under the interval in effect.
        $nextAt = PullDue::at($row->pull_next_at, $row->pull_started_at, (int) $row->pull_failures, $settings->pullIntervalMinutes);
        $backingOff = (int) $row->pull_failures > 0
            && $nextAt !== null
            && $nextAt->greaterThan($now);
        $result = $row->pull_result;

        return [
            'node_enabled'     => $nodeEnabled,
            'enabled'          => $enabled,
            'interval_minutes' => $settings->pullIntervalMinutes,
            'state'            => $state,
            'state_message'    => self::STATE_SENTENCES[$state] ?? $row->pull_message,
            'result'           => $result === null ? null : [
                'code'        => $result,
                'message'     => $row->pull_message,
                'at'          => self::time($row->pull_result_at),
                'needs_setup' => PullReasons::known($result) && PullReasons::isSetup($result),
            ],
            'commits'          => self::count($row->pull_commits),
            'ahead'            => self::count($row->pull_ahead),
            'behind'           => self::count($row->pull_behind),
            'fetched_at'       => self::time($row->pull_fetched_at),
            'next_attempt_at'  => ($state === 'off_node' || $state === 'off') ? null : self::time($nextAt),
            'backing_off'      => $backingOff,
            'can_pull_now'     => ! in_array($state, self::NO_PULL_NOW, true),
        ];
    }

    /** The state by its precedence: switches and the record first, then the row's own progress, then the last result. */
    private static function state(Project $project, ProjectLocation $row, bool $nodeEnabled, bool $enabled, CarbonInterface $now): string
    {
        return match (true) {
            ! $nodeEnabled                    => 'off_node',
            (bool) $project->paused           => 'paused',
            (bool) $project->missing          => 'missing',
            ! $enabled                        => 'off',
            $row->pull_interrupted_at !== null => 'interrupted',
            $row->pull_until !== null && $row->pull_until->greaterThan($now) => 'pulling',
            $row->pull_queued_token !== null  => 'queued',
            $row->pull_result === null        => 'never',
            default                           => PullReasons::known($row->pull_result) ? PullReasons::group($row->pull_result) : 'failed',
        };
    }

    private static function count(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function time(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }
}
