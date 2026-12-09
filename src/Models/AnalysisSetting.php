<?php

namespace ClarionApp\ProjectPortfolio\Models;

use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Database\Eloquent\Model;

/**
 * The node's analysis model choice: one row per node, keyed by node_id.
 * Never bridged, so each node keeps its own choice. server_id and model are
 * both set or both null.
 */
class AnalysisSetting extends Model
{
    protected $table = 'project_portfolio_settings';

    protected $primaryKey = 'node_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }

    public function setAttribute($key, $value)
    {
        if ($key === 'model' && is_string($value)) {
            $value = TextCut::cut($value, 255);
        }

        return parent::setAttribute($key, $value);
    }
}
