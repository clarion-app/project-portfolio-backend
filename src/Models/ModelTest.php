<?php

namespace ClarionApp\ProjectPortfolio\Models;

use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A user's test of a server and model on this node: one row per node and
 * user. Never bridged.
 *
 * The model is kept as requested (control characters removed, cut to 255
 * characters); the failure sentence is cut to one line of 255 characters.
 */
class ModelTest extends Model
{
    use HasUuids;

    protected $table = 'project_portfolio_model_tests';

    protected $guarded = [];

    /** @var array<string, array{0: 'line'|'cut', 1: int}> */
    private const TEXT_CUTS = [
        'model'  => ['cut', 255],
        'reason' => ['line', 255],
    ];

    protected function casts(): array
    {
        return [
            'queued_at'   => 'datetime',
            'started_at'  => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function setAttribute($key, $value)
    {
        if (isset(self::TEXT_CUTS[$key]) && is_string($value)) {
            [$mode, $limit] = self::TEXT_CUTS[$key];
            $value = TextCut::{$mode}($value, $limit);
        }

        return parent::setAttribute($key, $value);
    }
}
