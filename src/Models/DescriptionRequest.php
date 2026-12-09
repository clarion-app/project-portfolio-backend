<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One description request counted towards the node's daily limit; one row
 * per attempt (attempt_id is unique). Never bridged.
 */
class DescriptionRequest extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'project_portfolio_description_requests';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
        ];
    }
}
