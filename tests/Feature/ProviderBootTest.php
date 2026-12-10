<?php

namespace Tests\Feature;

use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\PortfolioOperations;
use Tests\TestCase;

/**
 * R8: the provider merges the package config, guards pure configuration
 * (throwing a RuntimeException that names the offending key), performs no
 * query at boot, and appends the ten package patterns to the llm-client
 * api denylist, keeping the existing entries.
 */
class ProviderBootTest extends TestCase
{
    private static array $bootQueries = [];
    private static ?int $queriesAtEndOfBoot = null;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // An existing denylist entry the package must preserve.
        $app['config']->set('llm-client.api_denylist', ['/existing/pattern*']);

        // Measure the queries the boot performs: the listener is attached
        // before the providers boot, the snapshot taken at the end of the
        // boot.
        self::$bootQueries = [];
        self::$queriesAtEndOfBoot = null;
        DB::connection()->listen(function ($event) {
            self::$bootQueries[] = $event->sql;
        });
        $app->booted(function () {
            self::$queriesAtEndOfBoot = count(self::$bootQueries);
        });
    }

    #[Test]
    public function the_config_defaults_are_the_ones_the_design_names(): void
    {
        $expected = [
            'allowed_roots'       => '',
            'scan_interval_minutes' => 15,
            'run_seconds'         => 45,
            'check_seconds'       => 20,
            'git_timeout_seconds' => 10,
            'claim_seconds'       => 60,
            'scan_mutex_minutes'  => 2,
            'file_cap'            => 5000,
            'manifest_max_bytes'  => 262144,
            'git_binary'          => 'git',
        ];

        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, config('project-portfolio'), "config key project-portfolio.$key");
            $this->assertSame($value, config("project-portfolio.$key"), "default for $key");
        }
    }

    #[DataProvider('badSettings')]
    #[Test]
    public function booting_with_an_invalid_setting_throws_and_names_the_key(string $key, mixed $value): void
    {
        config(["project-portfolio.$key" => $value]);

        $provider = $this->app->getProvider(ProjectPortfolioServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badSettings(): array
    {
        return [
            'scan_interval_minutes below 1'         => ['scan_interval_minutes', 0],
            'run + check >= the mutex window'      => ['run_seconds', 100],
            'the mutex window is too small'        => ['scan_mutex_minutes', 1],
            'claim_seconds <= check_seconds'       => ['claim_seconds', 20],
            'git_timeout_seconds > check_seconds'  => ['git_timeout_seconds', 30],
        ];
    }

    #[Test]
    public function a_fresh_app_boot_performs_no_query(): void
    {
        $this->assertNotNull(self::$queriesAtEndOfBoot, 'premise: the boot window was measured');
        $this->assertSame(0, self::$queriesAtEndOfBoot, 'no query at boot');
    }

    #[Test]
    public function the_denylist_gains_the_ten_package_patterns_and_keeps_the_existing_entries(): void
    {
        $denylist = config('llm-client.api_denylist');

        foreach (PortfolioOperations::DENYLIST as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "the package pattern '$pattern' exactly once");
        }
        foreach (PortfolioOperations::OLD_WHOLE_PACKAGE_PATTERNS as $pattern) {
            $this->assertNotContains($pattern, $denylist, "the whole-package pattern '$pattern' is no longer added");
        }
        $this->assertContains('/existing/pattern*', $denylist, 'the existing entries are kept');
    }
}
