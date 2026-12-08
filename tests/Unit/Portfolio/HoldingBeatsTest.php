<?php

namespace Tests\Unit\Portfolio;

use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R17: the holder of a location is the claim with the higher epoch; equal
 * epochs resolve to the smaller node id in byte order. A claim never beats
 * itself, so a node's own row is never "beaten" by itself.
 */
class HoldingBeatsTest extends TestCase
{
    #[Test]
    public function the_higher_epoch_wins_regardless_of_node_id(): void
    {
        $this->assertTrue(Holding::beats(10, self::NODE_B, 9, self::NODE_A));
        $this->assertFalse(Holding::beats(9, self::NODE_A, 10, self::NODE_B));
    }

    #[Test]
    public function equal_epochs_resolve_to_the_smaller_node_id_in_byte_order(): void
    {
        $this->assertTrue(Holding::beats(5, self::NODE_A, 5, self::NODE_B));
        $this->assertFalse(Holding::beats(5, self::NODE_B, 5, self::NODE_A));
    }

    #[Test]
    public function a_claim_never_beats_itself(): void
    {
        $this->assertFalse(Holding::beats(7, self::NODE_A, 7, self::NODE_A));
        $this->assertFalse(Holding::beats(0, self::NODE_A, 0, self::NODE_A));
    }
}
