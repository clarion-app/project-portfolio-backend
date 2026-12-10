<?php

namespace Tests\Feature;

use ClarionApp\ProjectPortfolio\Jobs\PullProjectJob;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The pull settings of a node: their defaults, the boot guard that refuses
 * a bad combination by naming the keys involved (fetch + update within the
 * pull limit, the pull lease outliving the job's own timeout, a
 * consistency budget of at least a second, whole numbers), the job's
 * timeout derived from the pull limit, the 60-minute floor of the interval
 * and the node switch.
 */
class PullConfigBootTest extends TestCase
{
    #[Test]
    public function the_pull_defaults_are_the_ones_the_design_names(): void
    {
        $expected = [
            'pull_enabled'                 => true,
            'pull_interval_minutes'        => 60,
            'pull_fetch_seconds'           => 40,
            'pull_update_seconds'          => 15,
            'pull_seconds'                 => 55,
            'pull_consistency_seconds'     => 10,
            'pull_claim_seconds'           => 120,
            'pull_queued_pending_seconds'  => 180,
            'pull_per_run'                 => 20,
            'pull_in_flight'               => 6,
            'pull_mutex_minutes'           => 2,
            'pull_backoff_cap_minutes'     => 1440,
            'ssh_binary'                   => 'ssh',
            'timeout_binary'               => 'timeout',
            'setsid_binary'                => 'setsid',
            'pull_use_ssh_agent'           => true,
        ];

        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, config('project-portfolio'), "config key project-portfolio.{$key}");
            $this->assertEquals($value, config("project-portfolio.{$key}"), "default for {$key}");
        }
        foreach (['pull_home', 'pull_ssh_auth_sock_override'] as $key) {
            $this->assertArrayHasKey($key, config('project-portfolio'), "config key project-portfolio.{$key}");
            $this->assertNull(config("project-portfolio.{$key}"), "{$key} is null by default");
        }
    }

    #[Test]
    public function the_defaults_boot(): void
    {
        $this->bootProvider();

        $this->assertSame(55, (int) config('project-portfolio.pull_seconds'), 'the defaults are kept');
    }

    /**
     * Each value breaks exactly one rule while the others keep their
     * defaults; the message names every key of the broken rule.
     *
     * @param array<string, mixed> $settings
     * @param list<string>         $keys
     */
    #[DataProvider('badSettings')]
    #[Test]
    public function booting_with_a_bad_pull_setting_throws_and_names_the_keys(array $settings, array $keys): void
    {
        config($this->prefixed($settings));

        try {
            $this->bootProvider();
        } catch (RuntimeException $e) {
            foreach ($keys as $key) {
                $this->assertStringContainsString($key, $e->getMessage(), "the message names {$key}");
            }

            return;
        }

        $this->fail('booting must refuse '.json_encode($settings));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> */
    public static function badSettings(): array
    {
        return [
            'fetch + update above the pull limit' => [['pull_fetch_seconds' => 41], ['pull_fetch_seconds', 'pull_update_seconds', 'pull_seconds']],
            'update above what the limit leaves'  => [['pull_update_seconds' => 16], ['pull_fetch_seconds', 'pull_update_seconds', 'pull_seconds']],
            'pull limit below fetch + update'     => [['pull_seconds' => 54], ['pull_fetch_seconds', 'pull_update_seconds', 'pull_seconds']],
            'lease shorter than the job + 10 s'   => [['pull_claim_seconds' => 94], ['pull_seconds', 'pull_claim_seconds']],
            'pull limit too long for the lease'   => [['pull_seconds' => 81, 'pull_fetch_seconds' => 40, 'pull_update_seconds' => 15], ['pull_seconds', 'pull_claim_seconds']],
            'no consistency budget'               => [['pull_consistency_seconds' => 0], ['pull_consistency_seconds']],
            'negative consistency budget'         => [['pull_consistency_seconds' => -1], ['pull_consistency_seconds']],
            'interval not a number'               => [['pull_interval_minutes' => 'hourly'], ['pull_interval_minutes']],
            'interval fractional'                 => [['pull_interval_minutes' => '1.5'], ['pull_interval_minutes']],
            'no pulls per run'                    => [['pull_per_run' => 0], ['pull_per_run']],
            'pulls per run not a number'          => [['pull_per_run' => 'many'], ['pull_per_run']],
            'nothing in flight'                   => [['pull_in_flight' => 0], ['pull_in_flight']],
            'in flight fractional'                => [['pull_in_flight' => 2.5], ['pull_in_flight']],
            'queued wait below 60 seconds'        => [['pull_queued_pending_seconds' => 59], ['pull_queued_pending_seconds']],
            'fetch limit not a number'            => [['pull_fetch_seconds' => 'forty'], ['pull_fetch_seconds']],
        ];
    }

    /**
     * Values on the boundary of each rule, and whole numbers written as
     * text (environment values arrive as strings), boot.
     *
     * @param array<string, mixed> $settings
     */
    #[DataProvider('acceptedSettings')]
    #[Test]
    public function booting_with_an_accepted_pull_setting_succeeds(array $settings): void
    {
        config($this->prefixed($settings));

        $this->bootProvider();

        foreach ($settings as $key => $value) {
            $this->assertSame($value, config("project-portfolio.{$key}"), "{$key} is kept");
        }
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function acceptedSettings(): array
    {
        return [
            'fetch + update equal to the limit' => [['pull_fetch_seconds' => 40, 'pull_update_seconds' => 15, 'pull_seconds' => 55]],
            'lease exactly job + 10 s'          => [['pull_claim_seconds' => 95]],
            'consistency budget of 1 s'         => [['pull_consistency_seconds' => 1]],
            'interval as text'                  => [['pull_interval_minutes' => '90']],
            'interval below the floor'          => [['pull_interval_minutes' => 30]],
            'one pull per run'                  => [['pull_per_run' => 1]],
            'one in flight'                     => [['pull_in_flight' => 1]],
            'queued wait of 60 seconds'         => [['pull_queued_pending_seconds' => 60]],
            'short test limits'                 => [['pull_fetch_seconds' => 3, 'pull_update_seconds' => 2, 'pull_seconds' => 5, 'pull_claim_seconds' => 45]],
        ];
    }

    #[Test]
    public function the_job_timeout_is_the_pull_limit_plus_30_seconds(): void
    {
        $job = new PullProjectJob(self::NODE_A, '33333333-3333-4333-8333-333333333333', '44444444-4444-4444-8444-444444444444');
        $this->assertSame(85, $job->timeout, 'pull_seconds 55 + 30');

        config(['project-portfolio.pull_seconds' => 20, 'project-portfolio.pull_fetch_seconds' => 10, 'project-portfolio.pull_update_seconds' => 5]);
        $job = new PullProjectJob(self::NODE_A, '33333333-3333-4333-8333-333333333333', '44444444-4444-4444-8444-444444444444');
        $this->assertSame(50, $job->timeout, 'pull_seconds 20 + 30');
    }

    #[Test]
    public function the_default_job_timeout_stays_below_the_default_retry_after(): void
    {
        $job = new PullProjectJob(self::NODE_A, '33333333-3333-4333-8333-333333333333', '44444444-4444-4444-8444-444444444444');

        $this->assertIsInt($job->timeout);
        $this->assertLessThan(90, $job->timeout, "below the database queue's default retry_after of 90 s");
        $this->assertLessThan((int) config('project-portfolio.pull_claim_seconds'), $job->timeout + 10, 'the lease outlives the job by more than 10 s');
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    public static function intervals(): array
    {
        return [
            '30 is used as 60'  => [30, 60],
            '1 is used as 60'   => [1, 60],
            '60 stays 60'       => [60, 60],
            '90 stays 90'       => [90, 90],
            '90 as text'        => ['90', 90],
            '1440 stays 1440'   => [1440, 1440],
        ];
    }

    #[DataProvider('intervals')]
    #[Test]
    public function the_interval_has_a_60_minute_floor(mixed $configured, int $used): void
    {
        config(['project-portfolio.pull_interval_minutes' => $configured]);

        $this->assertSame($used, PullSettings::intervalMinutes());
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function switches(): array
    {
        return [
            'false'           => [false, false],
            '"false"'         => ['false', false],
            '"0"'             => ['0', false],
            '"off"'           => ['off', false],
            '"no"'            => ['no', false],
            '"FALSE"'         => ['FALSE', false],
            'true'            => [true, true],
            '"true"'          => ['true', true],
            '"yes"'           => ['yes', true],
            '"1"'             => ['1', true],
            '"on"'            => ['on', true],
            'null'            => [null, true],
            'anything else'   => ['sometimes', true],
        ];
    }

    #[DataProvider('switches')]
    #[Test]
    public function the_node_switch_is_off_only_for_false_like_values(mixed $configured, bool $enabled): void
    {
        config(['project-portfolio.pull_enabled' => $configured]);

        $this->assertSame($enabled, PullSettings::nodeEnabled());
    }

    // ------------------------------------------------------------------

    private function bootProvider(): void
    {
        $provider = $this->app->getProvider(ProjectPortfolioServiceProvider::class);
        $this->assertNotNull($provider, 'premise: the package provider is registered');
        $provider->boot();
    }

    /** @param array<string, mixed> $settings */
    private function prefixed(array $settings): array
    {
        $prefixed = [];
        foreach ($settings as $key => $value) {
            $prefixed["project-portfolio.{$key}"] = $value;
        }

        return $prefixed;
    }
}
