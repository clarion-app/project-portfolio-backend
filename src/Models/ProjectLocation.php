<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * DM: the per-node project location and checking state. Not bridged, never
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
        ];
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
