<?php

namespace Tests\Unit\Support;

use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R1: this node's identity is the backend's configured node id
 * (clarion.node_id), trimmed. An empty, whitespace, null or non-UUID id
 * yields null — an unset node is a state the scan skips, not a crash.
 */
class NodeIdentityTest extends TestCase
{
    #[DataProvider('identities')]
    #[Test]
    public function the_configured_node_id_is_returned_trimmed_or_null(string|null $raw, ?string $expected): void
    {
        config(['clarion.node_id' => $raw]);

        $this->assertSame($expected, NodeIdentity::current());
    }

    /** @return array<string, array{0: string|null, 1: ?string}> */
    public static function identities(): array
    {
        return [
            'a configured uuid, trimmed' => ["  ".self::NODE_A."  ", self::NODE_A],
            'an empty string'           => ['', null],
            'whitespace only'           => ["   \t\n", null],
            'null'                      => [null, null],
            'a non-uuid'               => ['not-a-uuid', null],
            'a uuid with a trailing dot' => [self::NODE_A.'.', null],
        ];
    }
}
