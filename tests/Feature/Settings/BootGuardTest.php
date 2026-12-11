<?php

namespace Tests\Feature\Settings;

use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\SavesNodeSettings;
use Tests\TestCase;

/**
 * The boot guard reads the node's configuration only. An invalid
 * configured value still stops the application from booting even when a
 * valid value is saved for this node; booting never queries the settings
 * table, and succeeds on a node whose settings table does not exist yet.
 */
class BootGuardTest extends TestCase
{
    use SavesNodeSettings;

    private const TABLE = 'project_portfolio_node_settings';

    /** @var list<string> every query the application made while it booted */
    private static array $bootQueries = [];

    private static bool $booting = false;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        self::$bootQueries = [];
        self::$booting = false;
        $app->booting(static function () use ($app): void {
            self::$booting = true;
            $app['db']->connection()->listen(static function ($event): void {
                if (self::$booting) {
                    self::$bootQueries[] = $event->sql;
                }
            });
        });
        $app->booted(static function (): void {
            self::$booting = false;
        });
    }

    /** @return array<string, array{0: string, 1: mixed, 2: string, 3: int}> configured key, invalid value, saved column, valid saved value */
    public static function invalidConfigured(): array
    {
        return [
            'scan interval 0'              => ['scan_interval_minutes', 0, 'scan_interval_minutes', 30],
            'requests per run not whole'   => ['describe_per_run_limit', '2.5', 'requests_per_run', 5],
            'requests per day not whole'   => ['describe_daily_limit', 'many', 'requests_per_day', 50],
            'pull interval 0'              => ['pull_interval_minutes', 0, 'pull_interval_minutes', 120],
        ];
    }

    #[Test]
    #[DataProvider('invalidConfigured')]
    public function an_invalid_configured_value_stops_boot_even_with_a_valid_saved_value(string $key, mixed $value, string $column, int $saved): void
    {
        $this->saveNodeSettings([$column => $saved]);
        config(["project-portfolio.{$key}" => $value]);

        try {
            $this->bootProvider();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($key, $e->getMessage(), 'the message names the configured key');

            return;
        }

        $this->fail("booting must refuse {$key} = ".json_encode($value).' whatever is saved');
    }

    #[Test]
    public function booting_makes_no_query_on_the_settings_table(): void
    {
        foreach (self::$bootQueries as $sql) {
            $this->assertStringNotContainsString(self::TABLE, $sql, 'the application boot queried the settings table');
        }

        $this->saveNodeSettings([
            'allowed_locations'     => ['/srv/saved'],
            'pull_enabled'          => false,
            'pull_interval_minutes' => 120,
            'scan_interval_minutes' => 30,
            'requests_per_run'      => 5,
            'requests_per_day'      => 50,
        ]);
        $queries = [];
        DB::listen(static function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });

        $this->bootProvider();

        foreach ($queries as $sql) {
            $this->assertStringNotContainsString(self::TABLE, $sql, 'the boot guard queried the settings table');
        }
    }

    #[Test]
    public function booting_succeeds_when_the_settings_table_does_not_exist(): void
    {
        Schema::drop(self::TABLE);
        $this->assertFalse(Schema::hasTable(self::TABLE), 'premise: the table is gone');

        $this->bootProvider();

        $this->assertFalse(Schema::hasTable(self::TABLE), 'booting created nothing');
    }

    private function bootProvider(): void
    {
        $provider = $this->app->getProvider(ProjectPortfolioServiceProvider::class);
        $this->assertNotNull($provider, 'premise: the package provider is registered');
        $provider->boot();
    }
}
