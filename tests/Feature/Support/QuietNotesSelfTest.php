<?php

namespace Tests\Feature\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\QuietNotes;
use Tests\TestCase;

/**
 * The quiet-notes helper, like every helper that selects rows, refuses to
 * find none unless the caller says so by name. It clears the starting
 * point, what was seen and since when a note is owed on the given node's
 * rows only, and leaves every other column alone.
 */
class QuietNotesSelfTest extends TestCase
{
    use QuietNotes;

    #[Test]
    public function it_fails_when_this_node_has_no_location_rows(): void
    {
        $failed = null;
        try {
            $this->settleNoteStartingPoints();
        } catch (AssertionFailedError $e) {
            $failed = $e->getMessage();
        }

        $this->assertNotNull($failed, 'finding no location row is a failure');
        $this->assertStringContainsString(self::NODE_A, (string) $failed, 'the failure names the node');
    }

    #[Test]
    public function it_fails_for_another_node_with_no_rows_and_accepts_none_when_told_to(): void
    {
        $failed = false;
        try {
            $this->settleNoteStartingPoints(self::NODE_B);
        } catch (AssertionFailedError) {
            $failed = true;
        }
        $this->assertTrue($failed, 'finding no location row of node B is a failure');

        $this->settleNoteStartingPoints(self::NODE_B, allowEmpty: true);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('project_portfolio_locations')->count(), 'nothing was written');
    }

    #[Test]
    public function it_clears_the_three_note_columns_on_the_given_nodes_rows_only(): void
    {
        $owed = [
            'note_base_kind'        => 'git',
            'note_base_fingerprint' => str_repeat('a', 64),
            'note_base_head_oid'    => str_repeat('c', 40),
            'note_seen_fingerprint' => str_repeat('b', 64),
            'note_owed_since'       => '2026-12-10 10:00:00',
            'note_attempted_at'     => '2026-12-10 09:00:00',
        ];
        $this->insertLocation(self::NODE_A, 'p-a1', $owed);
        $this->insertLocation(self::NODE_A, 'p-a2', $owed);
        $this->insertLocation(self::NODE_B, 'p-b', $owed);

        $this->settleNoteStartingPoints();

        foreach (['p-a1', 'p-a2'] as $projectId) {
            $row = (array) \Illuminate\Support\Facades\DB::table('project_portfolio_locations')
                ->where('node_id', self::NODE_A)->where('project_id', $projectId)->first();
            $this->assertNull($row['note_base_fingerprint'], "{$projectId}: no starting point");
            $this->assertNull($row['note_seen_fingerprint'], "{$projectId}: nothing seen");
            $this->assertNull($row['note_owed_since'], "{$projectId}: nothing owed");
            $this->assertSame('git', $row['note_base_kind'], "{$projectId}: other columns are left alone");
            $this->assertSame(str_repeat('c', 40), $row['note_base_head_oid']);
            $this->assertNotNull($row['note_attempted_at']);
        }

        $other = (array) \Illuminate\Support\Facades\DB::table('project_portfolio_locations')
            ->where('node_id', self::NODE_B)->where('project_id', 'p-b')->first();
        $this->assertSame(str_repeat('a', 64), $other['note_base_fingerprint'], "another node's rows are left alone");
        $this->assertSame(str_repeat('b', 64), $other['note_seen_fingerprint']);
        $this->assertNotNull($other['note_owed_since']);
    }

    private function insertLocation(string $nodeId, string $projectId, array $columns): void
    {
        \Illuminate\Support\Facades\DB::table('project_portfolio_locations')->insert($columns + [
            'node_id'       => $nodeId,
            'project_id'    => $projectId,
            'holder_epoch'  => 1,
            'path'          => '/projects/'.$projectId,
            'path_hash'     => hash('sha256', $nodeId.$projectId),
            'next_check_at' => '2026-12-10 10:00:00',
        ]);
    }
}
