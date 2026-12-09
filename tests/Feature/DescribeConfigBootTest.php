<?php

namespace Tests\Feature;

use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The description settings of a node: their defaults, the boot guard that
 * refuses a bad value by naming its key (without a query, with
 * llm-client's provider registered too), and the derived bound on one
 * description request and its attempt lease.
 */
class DescribeConfigBootTest extends TestCase
{
    private static array $bootQueries = [];
    private static ?int $queriesAtEndOfBoot = null;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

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
    public function the_description_defaults_are_the_ones_the_design_names(): void
    {
        $expected = [
            'describe_per_run_limit' => 20,
            'describe_daily_limit'   => 200,
            'describe_mutex_minutes' => 2,
            'readme_max_bytes'       => 65536,
            'queued_pending_seconds' => 900,
        ];

        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, config('project-portfolio'), "config key project-portfolio.{$key}");
            $this->assertEquals($value, config("project-portfolio.{$key}"), "default for {$key}");
        }
    }

    #[DataProvider('badSettings')]
    #[Test]
    public function booting_with_an_invalid_description_setting_throws_and_names_the_key(string $key, mixed $value): void
    {
        config(["project-portfolio.{$key}" => $value]);

        $provider = $this->app->getProvider(ProjectPortfolioServiceProvider::class);
        $this->assertNotNull($provider, 'premise: the package provider is registered');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badSettings(): array
    {
        return [
            'negative per-run limit'          => ['describe_per_run_limit', -1],
            'non-integer per-run limit'       => ['describe_per_run_limit', 'twenty'],
            'fractional per-run limit'        => ['describe_per_run_limit', '2.5'],
            'negative daily limit'            => ['describe_daily_limit', -5],
            'non-integer daily limit'         => ['describe_daily_limit', 'lots'],
            'fractional daily limit'          => ['describe_daily_limit', 1.5],
            'README bound below 1,024 bytes'  => ['readme_max_bytes', 1023],
            'queued wait below 60 seconds'    => ['queued_pending_seconds', 59],
        ];
    }

    /** Environment values arrive as strings, so a whole number written as text is a valid limit, and 0 is allowed. */
    #[DataProvider('acceptedSettings')]
    #[Test]
    public function booting_with_an_accepted_description_setting_succeeds(string $key, mixed $value): void
    {
        config(["project-portfolio.{$key}" => $value]);

        $this->app->getProvider(ProjectPortfolioServiceProvider::class)->boot();

        $this->assertSame($value, config("project-portfolio.{$key}"), 'the value is kept');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function acceptedSettings(): array
    {
        return [
            'per-run limit 0'             => ['describe_per_run_limit', 0],
            'per-run limit as text'       => ['describe_per_run_limit', '5'],
            'daily limit 0'               => ['describe_daily_limit', 0],
            'daily limit as text'         => ['describe_daily_limit', '50'],
            'README bound of 1,024 bytes' => ['readme_max_bytes', 1024],
            'queued wait of 60 seconds'   => ['queued_pending_seconds', 60],
        ];
    }

    #[Test]
    public function a_fresh_boot_with_llm_client_registered_performs_no_query(): void
    {
        $this->assertNotNull($this->app->getProvider(\ClarionApp\LlmClient\LlmClientServiceProvider::class), "premise: llm-client's provider is registered");
        $this->assertNotNull(self::$queriesAtEndOfBoot, 'premise: the boot window was measured');
        $this->assertSame(0, self::$queriesAtEndOfBoot, 'no query at boot');
    }

    #[Test]
    public function one_request_is_bounded_by_the_model_timeout_plus_the_material_time_and_a_margin(): void
    {
        // Defaults: max(240, 240, 240) + check_seconds (20) + 40.
        $this->assertSame(300, RequestBound::seconds(), 'the default bound');
        $this->assertSame(330, RequestBound::leaseSeconds(), 'the attempt lease is the bound + 30');
    }

    #[Test]
    public function the_bound_follows_the_larger_of_the_model_timeouts(): void
    {
        config(['llm-client.providers.openai.timeout' => 600]);
        $this->assertSame(660, RequestBound::seconds(), 'openai 600 s');
        $this->assertSame(690, RequestBound::leaseSeconds());

        config(['llm-client.providers.openai.timeout' => 240, 'llm-client.providers.anthropic.timeout' => 500]);
        $this->assertSame(560, RequestBound::seconds(), 'anthropic 500 s');

        config(['llm-client.providers.anthropic.timeout' => 240, 'llm-client.providers.llama_cpp.timeout' => 700]);
        $this->assertSame(760, RequestBound::seconds(), 'llama.cpp 700 s');
        $this->assertSame(790, RequestBound::leaseSeconds());

        // A shorter provider timeout never lowers the bound below 240 + 60.
        config([
            'llm-client.providers.openai.timeout'    => 30,
            'llm-client.providers.anthropic.timeout' => 30,
            'llm-client.providers.llama_cpp.timeout' => 30,
        ]);
        $this->assertSame(300, RequestBound::seconds(), 'never below the 240 s floor');
    }

    #[Test]
    public function the_bound_includes_the_check_time(): void
    {
        config(['project-portfolio.check_seconds' => 30]);

        $this->assertSame(310, RequestBound::seconds(), '240 + 30 + 40');
        $this->assertSame(340, RequestBound::leaseSeconds());
    }
}
