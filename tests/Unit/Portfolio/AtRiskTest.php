<?php

namespace Tests\Unit\Portfolio;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Portfolio\AtRisk;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DM: a project is at risk when kind = git, git_uncommitted > 0,
 * git_uncommitted_since is older than 7 days (strictly — exactly 7 days
 * is not), and the project is not missing. Stale uncommitted work is the
 * signal; plain projects, clean trees and missing projects are not.
 */
class AtRiskTest extends TestCase
{
    #[After]
    protected function clearTestNow(): void
    {
        Carbon::setTestNow();
    }

    #[DataProvider('scenarios')]
    #[Test]
    public function the_risk_is_derived_from_the_project(string $kind, ?int $uncommitted, ?int $days, bool $missing, bool $expected): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        $project = new Project([
            'kind'                  => $kind,
            'git_uncommitted'       => $uncommitted,
            'git_uncommitted_since' => $days !== null ? $now->clone()->subDays($days) : null,
            'missing'               => $missing,
        ]);

        $this->assertSame($expected, AtRisk::of($project, $now));
    }

    /** @return array<string, array{0: string, 1: ?int, 2: ?int, 3: bool, 4: bool}> */
    public static function scenarios(): array
    {
        return [
            'stale uncommitted git work is at risk'    => ['git', 3, 8, false, true],
            'a plain project is not'                 => ['plain', null, null, false, false],
            'a clean git tree is not'                => ['git', 0, 8, false, false],
            'a missing project is not'               => ['git', 3, 8, true, false],
            'changes exactly seven days old are not' => ['git', 3, 7, false, false],
        ];
    }
}
