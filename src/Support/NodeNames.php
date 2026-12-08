<?php

namespace ClarionApp\ProjectPortfolio\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I5: the holding node's display name, from the backend's local_nodes
 * (node_id unique, name) where that table exists. Null when it does not, or
 * no row matches; the name is cut to 120 with TextCut::line(). The client
 * then shows the node id.
 */
final class NodeNames
{
    public static function nameOf(string $nodeId): ?string
    {
        if (! Schema::hasTable('local_nodes')) {
            return null;
        }

        $row = DB::table('local_nodes')->where('node_id', $nodeId)->first(['name']);

        if ($row === null) {
            return null;
        }

        return TextCut::line($row->name, 120);
    }
}
