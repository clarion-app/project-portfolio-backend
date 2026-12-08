<?php

namespace Tests\Feature\Http\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * The 409 sentences from contracts/api.md, fixed and asserted verbatim. A
 * shared helper proves a 409 body is the exact reason and sentence (≤ 255
 * bytes, no path, user id or node id).
 */
trait ActionRefusals
{
    public const NOT_ON_THIS_NODE = 'This project\'s directory is on another of your nodes. Open the portfolio on that node to check, pause or resume it.';
    public const PAUSED = 'This project is paused. Resume it to check it.';
    public const NEEDS_RE_ADD = 'This node no longer has this project\'s directory on record. Add the same path again to resume checking.';
    public const ALREADY_HELD_HERE = 'This project is already held by this node at that directory.';

    /** @return array<string, string> reason → sentence */
    public static function sentences(): array
    {
        return [
            'not_on_this_node' => self::NOT_ON_THIS_NODE,
            'paused'           => self::PAUSED,
            'needs_re_add'     => self::NEEDS_RE_ADD,
            'already_held_here' => self::ALREADY_HELD_HERE,
        ];
    }

    /**
     * Assert a 409 refusal body: the exact reason and the fixed sentence,
     * ≤ 255 bytes, containing no path, user id or node id.
     */
    protected function assertConflict(
        TestResponse $response,
        string $reason,
        ?string $path = null,
        ?string $userId = null,
        ?string $nodeId = null,
    ): void {
        $sentence = self::sentences()[$reason];

        $response->assertStatus(409);
        $response->assertJson(['reason' => $reason, 'message' => $sentence]);

        $message = (string) $response->json('message');
        $this->assertLessThanOrEqual(255, strlen($message), "the {$reason} sentence is ≤ 255 bytes");
        if ($path !== null) {
            $this->assertFalse(str_contains($message, $path), "the {$reason} sentence must not contain the path");
        }
        if ($userId !== null) {
            $this->assertFalse(str_contains($message, $userId), "the {$reason} sentence must not contain the user id");
        }
        if ($nodeId !== null && $nodeId !== '') {
            $this->assertFalse(str_contains($message, $nodeId), "the {$reason} sentence must not contain the node id");
        }
    }
}
