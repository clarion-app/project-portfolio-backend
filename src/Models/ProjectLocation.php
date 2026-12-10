<?php

namespace ClarionApp\ProjectPortfolio\Models;

use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Database\Eloquent\Model;

/**
 * The per-node project location and checking state. Not bridged, never
 * published, never in a resource except on the holding node.
 *
 * Primary key (node_id, project_id): Eloquent has no composite keys, so the
 * model sets $incrementing = false and overrides setKeysForSaveQuery() to
 * scope every save and delete by both columns; every query on the table
 * filters on node_id.
 */
class ProjectLocation extends Model
{
    protected $table = 'project_portfolio_locations';

    protected $guarded = [];

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'next_check_at'        => 'datetime',
            'check_requested_at'   => 'datetime',
            'last_checked_at'      => 'datetime',
            'last_success_at'      => 'datetime',
            'claimed_until'        => 'datetime',
            'coalesced_publish_at' => 'datetime',
            'describe_attempted_at' => 'datetime',
            'describe_failed_at'   => 'datetime',
            'note_base_detached'   => 'boolean',
            'note_base_uncommitted_count' => 'integer',
            'note_base_at'         => 'datetime',
            'note_owed_since'      => 'datetime',
            'note_hour_from'       => 'datetime',
            'note_attempted_at'    => 'datetime',
            'note_failed_at'       => 'datetime',
            'pull_enabled'         => 'boolean',
            'pull_next_at'         => 'datetime',
            'pull_requested_at'    => 'datetime',
            'pull_queued_at'       => 'datetime',
            'pull_started_at'      => 'datetime',
            'pull_until'           => 'datetime',
            'pull_result_at'       => 'datetime',
            'pull_commits'         => 'integer',
            'pull_ahead'           => 'integer',
            'pull_behind'          => 'integer',
            'pull_fetched_at'      => 'datetime',
            'pull_failures'        => 'integer',
            'pull_interrupted_at'  => 'datetime',
        ];
    }

    /**
     * Strings from outside are cut before saving: the failure and pull
     * sentences to one line of 255 characters, the starting branch the way the project
     * cuts its branch (255 characters, control characters and invalid
     * UTF-8 dropped, whitespace kept).
     */
    public function setAttribute($key, $value)
    {
        if (($key === 'describe_reason' || $key === 'note_reason' || $key === 'pull_message') && is_string($value)) {
            $value = TextCut::line($value, 255);
        } elseif ($key === 'note_base_branch' && is_string($value)) {
            $value = TextCut::cut($value, 255);
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Scope every save and delete to this node's row for this project, so
     * one node's row never touches another node's row for the same project.
     */
    protected function setKeysForSaveQuery($query)
    {
        return $query
            ->where('node_id', $this->node_id)
            ->where('project_id', $this->project_id);
    }
}
