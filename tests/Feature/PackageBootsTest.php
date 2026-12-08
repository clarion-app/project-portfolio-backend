<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The fast suite boots: the package provider registers, every hand-declared
 * table exists, the session api guard rejects unauthenticated calls, and the
 * bridge starts disabled and can be turned on with a recording spy.
 */
class PackageBootsTest extends TestCase
{
    public function test_the_package_boots_and_its_tables_are_declared(): void
    {
        foreach (['local_nodes', 'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "the hand-declared $table table must exist");
        }

        $this->assertTrue(config('eloquent-multichain-bridge.disabled'), 'the bridge is disabled by default in the fast suite');
        $this->assertSame(TestCase::NODE_A, config('clarion.node_id'));
    }

    public function test_a_user_can_act_and_the_api_layer_loads(): void
    {
        // No routes exist yet, so a call 404s at the router (not a 500) — proving
        // the route file loads and the api guard is resolvable.
        $this->get($this->api('/projects'))->assertNotFound();

        // actingAs() must not crash; the same 404 with an authenticated user.
        $this->actingAs($this->makeUser());
        $this->get($this->api('/projects'))->assertNotFound();
    }

    public function test_the_recording_bridge_can_be_switched_on(): void
    {
        $spy = $this->enableRecordingBridge();

        $this->assertFalse(config('eloquent-multichain-bridge.disabled'));
        $this->assertSame([], $spy->published);
    }
}
