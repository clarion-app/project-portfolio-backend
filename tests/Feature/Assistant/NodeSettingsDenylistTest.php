<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use ClarionApp\LlmClient\Services\DenylistMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\PortfolioOperations;
use Tests\TestCase;

/**
 * The six node settings operations are refused by llm-client's own denylist
 * before any HTTP call, through the package's existing settings patterns,
 * and the four offered operations are not.
 *
 * Every path is taken from where the assistant and a request really get it:
 * the template from the really generated description
 * (ApiManager::getOperationDetails(), what execute_operation resolves), the
 * served form from the application's own router (route()), each filled with
 * real values (every setting name the route takes, a real 64-hex location
 * key). Matching goes through llm-client's real DenylistMatcher against the
 * denylist after boot, and through its real ApiCallValidator. A node settings
 * route moved outside `settings/` would no longer be matched and this test
 * would fail.
 *
 * The real LlmClientServiceProvider is loaded as an extra provider, so its
 * shipped denylist is merged before the package appends to it, as on a node.
 */
class NodeSettingsDenylistTest extends TestCase
{
    use GeneratesApiDescription;

    /**
     * The six node settings operations, with the path parameter values each
     * route takes (every value the route constraint allows for `setting`).
     *
     * @var array<string, array<string, list<string>>>
     */
    private const NODE_SETTINGS = [
        'projectPortfolio.nodeSettings.show'           => [],
        'projectPortfolio.nodeSettings.update'         => ['setting' => ['pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day']],
        'projectPortfolio.nodeSettings.reset'          => ['setting' => ['pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day', 'allowed_locations']],
        'projectPortfolio.nodeSettings.addLocation'    => [],
        'projectPortfolio.nodeSettings.removal'        => ['key' => ['LOCATION_KEY']],
        'projectPortfolio.nodeSettings.removeLocation' => ['key' => ['LOCATION_KEY']],
    ];

    /** The two package patterns that cover every settings address. */
    private const SETTINGS_PATTERNS = [
        '/clarion-app/project-portfolio/settings*',
        '/api/clarion-app/project-portfolio/settings*',
    ];

    private const PROJECT_ID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

    private function bootIn(string $order): void
    {
        $this->useBootOrder($order, [LlmClientServiceProvider::class]);
    }

    /** A real location key: the sha256 of an allowed location's path. */
    private static function locationKey(): string
    {
        return hash('sha256', '/srv/code/team');
    }

    /** @return list<string> */
    private function denylist(string $order): array
    {
        $denylist = config('llm-client.api_denylist');
        $this->assertIsArray($denylist, "[$order] llm-client.api_denylist is a list");
        $this->assertNotEmpty($denylist, "[$order] llm-client.api_denylist is not empty");

        return $denylist;
    }

    /** @return array{path: string, method: string} the template and method execute_operation resolves */
    private function details(string $order, string $operationId): array
    {
        $details = (array) ApiManager::getOperationDetails($operationId);
        $this->assertNotEmpty($details, "[$order] $operationId: ApiManager has no details for it");

        return ['path' => (string) $details['path'], 'method' => strtoupper((string) $details['method'])];
    }

    /**
     * Every concrete parameter set for an operation: the cross product of
     * its parameters' values (one empty set when it has none).
     *
     * @param array<string, list<string>> $parameters
     * @return list<array<string, string>>
     */
    private static function parameterSets(array $parameters): array
    {
        $sets = [[]];
        foreach ($parameters as $name => $values) {
            $next = [];
            foreach ($sets as $set) {
                foreach ($values as $value) {
                    $next[] = $set + [$name => $value === 'LOCATION_KEY' ? self::locationKey() : $value];
                }
            }
            $sets = $next;
        }

        return $sets;
    }

    /**
     * The forms one call can take: the template as described, the template
     * filled in, and the URL the router serves it at (`/api` form), which is
     * also checked without its `/api` prefix.
     *
     * @param array<string, string> $set
     * @return list<string>
     */
    private function formsOf(string $order, string $operationId, string $template, array $set): array
    {
        $filled = $template;
        foreach ($set as $name => $value) {
            $filled = str_replace('{'.$name.'}', $value, $filled);
        }
        $this->assertStringNotContainsString('{', $filled, "[$order] $operationId: every path parameter of '$template' is filled");

        $served = route($operationId, $set, false);
        $this->assertStringStartsWith('/api/', $served, "[$order] $operationId: premise: the router serves it under /api");

        return array_values(array_unique([$template, $filled, '/api'.$filled, $served, substr($served, 4)]));
    }

    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_node_settings_path_is_refused_by_llm_clients_denylist_in_both_forms(string $order): void
    {
        $this->bootIn($order);
        $denylist = $this->denylist($order);

        $this->assertSame(
            array_keys(self::NODE_SETTINGS),
            array_values(array_filter(
                array_column(PortfolioOperations::ROWS, 0),
                static fn (string $id): bool => str_starts_with($id, 'projectPortfolio.nodeSettings.')
            )),
            "[$order] premise: the six node settings operations are the ones recorded"
        );

        $checked = 0;
        foreach (self::NODE_SETTINGS as $operationId => $parameters) {
            $details = $this->details($order, $operationId);

            foreach (self::parameterSets($parameters) as $set) {
                foreach ($this->formsOf($order, $operationId, $details['path'], $set) as $form) {
                    $matched = DenylistMatcher::matchesAny($denylist, $form);
                    $this->assertContains(
                        $matched,
                        self::SETTINGS_PATTERNS,
                        "[$order] $operationId: '$form' should be refused by a package settings pattern, the denylist matched ".var_export($matched, true)
                    );

                    $verdict = ApiCallValidator::validate($operationId, $details['method'], $form);
                    $this->assertSame('reject', $verdict['status'], "[$order] $operationId ({$details['method']} $form) should be rejected, got ".json_encode($verdict));
                    $checked++;
                }
            }
        }

        // Distinct forms per call: the template, the filled path and its
        // served `/api` form (the served form without `/api` is the filled
        // path; without parameters the template is too). show 2, update
        // 5 × 3, reset 6 × 3, addLocation 2, removal 3, removeLocation 3.
        $this->assertSame(2 + 15 + 18 + 2 + 3 + 3, $checked, "[$order] premise: every form of every node settings call was checked");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function no_offered_path_is_refused_by_llm_clients_denylist(string $order): void
    {
        $this->bootIn($order);
        $denylist = $this->denylist($order);

        $offered = PortfolioOperations::offeredRows();
        $this->assertCount(4, $offered, "[$order] premise: four operations are offered");

        foreach ($offered as [$operationId]) {
            $details = $this->details($order, $operationId);
            $set = str_contains($details['path'], '{id}') ? ['id' => self::PROJECT_ID] : [];

            foreach ($this->formsOf($order, $operationId, $details['path'], $set) as $form) {
                $matched = DenylistMatcher::matchesAny($denylist, $form);
                $this->assertNull($matched, "[$order] $operationId: the denylist refuses '$form' through '".(string) $matched."'");

                $verdict = ApiCallValidator::validate($operationId, $details['method'], $form);
                $this->assertSame('allow', $verdict['status'], "[$order] $operationId ({$details['method']} $form) should be allowed, got ".json_encode($verdict));
            }
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_package_adds_no_pattern_for_node_settings_beyond_its_ten(string $order): void
    {
        $this->bootIn($order);

        $ours = array_values(array_filter(
            $this->denylist($order),
            static fn ($pattern): bool => is_string($pattern) && str_contains($pattern, 'project-portfolio')
        ));
        sort($ours);
        $expected = PortfolioOperations::DENYLIST;
        sort($expected);

        $this->assertSame($expected, $ours, "[$order] the package's patterns are exactly the ten recorded ones");
        foreach (self::SETTINGS_PATTERNS as $pattern) {
            $this->assertContains($pattern, $ours, "[$order] premise: '$pattern' is one of the ten");
        }
    }
}
