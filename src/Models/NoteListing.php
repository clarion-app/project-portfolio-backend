<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A plain directory's starting listing on this node: the encoded file
 * list (`Notes\NoteListingCodec`) the location's note starting point was
 * taken from, with the fingerprint it encodes. Never bridged.
 *
 * Primary key (node_id, project_id): Eloquent has no composite keys, so
 * saves and deletes are scoped by both columns; writers use one upsert on
 * the key.
 */
class NoteListing extends Model
{
    protected $table = 'project_portfolio_note_listings';

    protected $guarded = [];

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'entry_count' => 'integer',
            'capped'      => 'boolean',
        ];
    }

    protected function setKeysForSaveQuery($query)
    {
        return $query
            ->where('node_id', $this->node_id)
            ->where('project_id', $this->project_id);
    }
}
