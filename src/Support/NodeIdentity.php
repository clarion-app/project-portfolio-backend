<?php

namespace ClarionApp\ProjectPortfolio\Support;

use Ramsey\Uuid\Uuid;

/**
 * R1: this node's identity is the backend's configured node id
 * (clarion.node_id), trimmed. An empty, whitespace, null or non-UUID id
 * yields null — an unset node is a state the scan skips, not a crash.
 */
final class NodeIdentity
{
    public static function current(): ?string
    {
        $raw = config('clarion.node_id');

        if (! is_string($raw)) {
            return null;
        }

        $id = trim($raw);

        if ($id === '' || ! Uuid::isValid($id)) {
            return null;
        }

        return $id;
    }
}
