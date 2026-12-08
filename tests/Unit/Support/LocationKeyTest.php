<?php

namespace Tests\Unit\Support;

use ClarionApp\ProjectPortfolio\Support\LocationKey;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R2: a location key is the uuid5 of (node id NUL real path) under the
 * fixed namespace 3c6e0b8a-1480-4f1e-9d2a-148000000001. The user id is not
 * an input, so a key is stable across users and never depends on one.
 * The NUL separator keeps adjacent segments from colliding.
 */
class LocationKeyTest extends TestCase
{
    #[Test]
    public function the_key_is_the_uuid5_of_node_id_nul_real_path_under_the_fixed_namespace(): void
    {
        // Expected values computed independently (Python uuid.uuid5 with the
        // namespace above), not derived from the implementation.
        $this->assertSame(
            '5f0ba146-893f-5e6f-ac6e-2c270cac3a04',
            LocationKey::for(self::NODE_A, '/home/dev/code/alpha'),
            'node A + /home/dev/code/alpha'
        );
        $this->assertSame(
            'e859eac4-8a7c-5cfc-8088-55ae68b3571e',
            LocationKey::for(self::NODE_B, '/srv/repo/beta'),
            'node B + /srv/repo/beta'
        );
    }

    #[Test]
    public function the_nul_separator_keeps_adjacent_segments_apart(): void
    {
        // ("a", "b/c") and ("a/b", "c") must not collide: without the NUL
        // both would hash the same byte string "ab/c". Expected values
        // computed independently (Python uuid.uuid5).
        $this->assertSame(
            'ab212e7a-e37d-58bf-9ad8-d7d3bbda77c2',
            LocationKey::for('a', 'b/c')
        );
        $this->assertSame(
            'ff549ce0-447b-516c-b43c-bd416729c74d',
            LocationKey::for('a/b', 'c')
        );
    }

    #[Test]
    public function the_key_is_deterministic_and_never_involves_the_user(): void
    {
        $first = LocationKey::for(self::NODE_A, '/home/dev/code/alpha');
        $again = LocationKey::for(self::NODE_A, '/home/dev/code/alpha');

        $this->assertSame($first, $again, 'the same (node, path) always yields the same key');
        $this->assertNotSame(
            LocationKey::for(self::NODE_A, '/home/dev/code/alpha'),
            LocationKey::for(self::NODE_B, '/home/dev/code/alpha'),
            'a different node id changes the key'
        );
    }
}
