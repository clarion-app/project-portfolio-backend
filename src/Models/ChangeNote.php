<?php

namespace ClarionApp\ProjectPortfolio\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Database\Eloquent\Model;

/**
 * A dated change note for one project: bridged user data (UUID key,
 * timestamps, soft deletes), readable on the owner's other nodes.
 *
 * Only the four datetimes are cast, so toArray() holds scalars a peer's
 * raw statement can bind. The text and the model name come from outside
 * and are cut to one line before saving.
 */
class ChangeNote extends Model
{
    use EloquentMultiChainBridge;

    /** The stream this model publishes to (the bridge reads it). */
    public $stream = 'project_portfolio_change_notes';

    protected $table = 'project_portfolio_change_notes';

    protected $guarded = [];

    /** @var array<string, array{0: 'line'|'cut', 1: int}> */
    public const TEXT_CUTS = [
        'text'  => ['line', 600],
        'model' => ['line', 255],
    ];

    protected function casts(): array
    {
        return [
            'written_at'   => 'datetime',
            'period_start' => 'datetime',
            'period_end'   => 'datetime',
            'deleted_at'   => 'datetime',
        ];
    }

    public function setAttribute($key, $value)
    {
        if (isset(self::TEXT_CUTS[$key]) && ($value === null || is_string($value))) {
            [$mode, $limit] = self::TEXT_CUTS[$key];
            $value = TextCut::{$mode}($value, $limit);
        }

        return parent::setAttribute($key, $value);
    }
}
