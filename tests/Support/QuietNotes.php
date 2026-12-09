<?php

namespace Tests\Support;

use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Support\Facades\DB;

/**
 * Keeps change notes out of a description test that changes a project
 * after its first check.
 *
 * settleNoteStartingPoints() puts a node's location rows back in the state
 * the change-notes migration leaves them in: no starting point, nothing
 * seen, nothing owed. No note is owed then, and the next successful check
 * sets a starting point silently through the real scan writer, so no note
 * work enters the description run the test is about.
 */
trait QuietNotes
{
    /** Null the note starting point of every location row of $nodeId (default: this node). */
    protected function settleNoteStartingPoints(?string $nodeId = null, bool $allowEmpty = false): void
    {
        $nodeId ??= NodeIdentity::current();
        if ($nodeId === null) {
            $this->fail('this node has no node id, so it has no location rows to settle');
        }

        $rows = DB::table('project_portfolio_locations')->where('node_id', $nodeId);
        if ((clone $rows)->count() === 0) {
            if (! $allowEmpty) {
                $this->fail("no location rows on {$nodeId} to settle");
            }

            return;
        }

        $rows->update([
            'note_base_fingerprint' => null,
            'note_seen_fingerprint' => null,
            'note_owed_since'       => null,
        ]);
    }
}
