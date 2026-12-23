<?php

namespace Tests\Feature\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatedPayloadsFixture;
use Tests\Support\ReplicatesRows;
use Tests\TestCase;

/**
 * A node applies what a Laravel 11 node published: every payload in
 * replicated-payloads.json inserted, updated and soft deleted through the
 * bridge's real `datastream:new-block` command, and read back through its
 * model (see Tests\Support\ReplicatedPayloadsFixture), on the fast suite's
 * SQLite schema.
 */
class ReplicatedPayloadApplyTest extends TestCase
{
    use ReplicatedPayloadsFixture;

    /**
     * Payloads the bridge refuses on Laravel 11, by fixture row name: none.
     *
     * @var array<string, array{exception: class-string, driver_code: int, driver_message: string, step: string}>
     */
    private const APPLY_REFUSED = [];

    #[Test]
    public function every_laravel_11_payload_applies_and_reads_back_as_published(): void
    {
        $this->applyEveryReplicatedPayload(self::APPLY_REFUSED);
    }

    protected function applyPayload(string $raw): void
    {
        (new ReplicatesRows($this, new RecordingMultiChain()))->applyRaw($raw);
    }
}
