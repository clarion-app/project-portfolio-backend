<?php

namespace Tests\Feature\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\QuietNotes;
use Tests\TestCase;

/**
 * The quiet-notes helper, like every helper that selects rows, refuses to
 * find none unless the caller says so by name. (What it writes is proven
 * once the note columns exist.)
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
}
