<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * R8: the compare-and-set claim that keeps one check and the sweep (and
 * two queued checks) from checking the same location at once.
 *
 * `claim()` wins the claim only when it is free or expired (one affected
 * row = won); it never overwrites an unexpired other claim. `release()`
 * clears the claim for the token that won it (a lapsed claim is never
 * cleared by a late check).
 */
final class ScanClaims
{
    /**
     * Win the claim for this node's row of the project. Returns the token
     * when won, null when the claim is held by an unexpired other or a
     * pull holds the row's pull lease (a check never runs beside a pull).
     */
    public static function claim(string $nodeId, string $projectId): ?string
    {
        $token = (string) Str::uuid();
        $until = now()->addSeconds((int) config('project-portfolio.claim_seconds', 60));

        $affected = DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', now()))
            ->where(fn ($q) => $q->whereNull('pull_until')->orWhere('pull_until', '<', now()))
            ->update([
                'claim_token' => $token,
                'claimed_until' => $until,
            ]);

        return $affected > 0 ? $token : null;
    }

    /** Clear the claim for the token that won it (token-scoped). */
    public static function release(string $nodeId, string $projectId, string $token): void
    {
        DB::table('project_portfolio_locations')
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->where('claim_token', $token)
            ->update([
                'claim_token' => null,
                'claimed_until' => null,
            ]);
    }
}
