<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Carbon\CarbonInterface;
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

    /** Requests counted on the node in the rolling 24 hours before $now (the daily limit's count). */
    public static function countedInLastDay(string $nodeId, CarbonInterface $now): int
    {
        return static::query()
            ->where('node_id', $nodeId)
            ->where('counted_at', '>', $now->copy()->subDay())
            ->count();
    }

    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
        ];
    }
}
