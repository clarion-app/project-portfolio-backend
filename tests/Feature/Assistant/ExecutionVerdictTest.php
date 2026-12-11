<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use ClarionApp\LlmClient\Services\DenylistMatcher;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\PortfolioOperations;
use Tests\TestCase;

/**
 * What llm-client's real call validator says about each of the twenty-three
 * portfolio operations, and the execution denylist the package contributes.
 *
 * The description is the really generated one, in both boot orders. The
 * real LlmClientServiceProvider is loaded as an extra provider (the trait
 * replaces the base test case's provider list), so its register() merges the
 * shipped llm-client config before the package's boot() appends to it, as on
 * a node. The validator is called the way execute_operation calls it: with
 * the operation's id, method and the path template the real
 * ApiManager::getOperationDetails() returns.
 *
 * Expected verdicts and patterns are literals (here and in
 * Tests\Support\PortfolioOperations), never read from the package's source.
 */
class ExecutionVerdictTest extends TestCase
{
    use GeneratesApiDescription;

    /**
     * The verdict for each operation, in the recorded order. The four offered
     * pass; the address-based patterns refuse pause, resume, pulling, pull,
     * move and every analysis-model operation; add and rename pass and remove
     * asks for confirmation, because the validator's denylist cannot tell them
     * from list and show by path, so the route refuses them instead.
     *
     * @var array<string, string>
     */
    private const VERDICTS = [
        'projectPortfolio.projects.index'       => 'allow',
        'projectPortfolio.projects.show'        => 'allow',
        'projectPortfolio.projects.changeNotes' => 'allow',
        'projectPortfolio.projects.check'       => 'allow',
        'projectPortfolio.projects.store'       => 'allow',
        'projectPortfolio.projects.update'      => 'allow',
        'projectPortfolio.projects.remove'      => 'confirm',
        'projectPortfolio.projects.pause'       => 'reject',
        'projectPortfolio.projects.resume'      => 'reject',
        'projectPortfolio.projects.pulling'     => 'reject',
        'projectPortfolio.projects.pull'        => 'reject',
        'projectPortfolio.projects.move'        => 'reject',
        'projectPortfolio.settings.show'        => 'reject',
        'projectPortfolio.settings.update'      => 'reject',
        'projectPortfolio.settings.clear'       => 'reject',
        'projectPortfolio.settings.test'        => 'reject',
        'projectPortfolio.settings.testResult'  => 'reject',
        'projectPortfolio.nodeSettings.show'        => 'reject',
        'projectPortfolio.nodeSettings.update'      => 'reject',
        'projectPortfolio.nodeSettings.reset'       => 'reject',
        'projectPortfolio.nodeSettings.addLocation' => 'reject',
        'projectPortfolio.nodeSettings.removal'     => 'reject',
        'projectPortfolio.nodeSettings.removeLocation' => 'reject',
    ];

    /** Rows whose verdict is llm-client's current, weak one; the route refuses them. */
    private const ROUTE_REFUSED = [
        'projectPortfolio.projects.store',
        'projectPortfolio.projects.update',
        'projectPortfolio.projects.remove',
    ];

    /** llm-client's shipped denylist, which the package must keep. */
    private const SHIPPED_DEFAULTS = [
        '/api/clarion-app/llm-client/*',
        '/api/clarion/system/*',
        '/api/clarion-app/multichain/*',
    ];

    private const UUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

    private function bootIn(string $order): void
    {
        $this->useBootOrder($order, [LlmClientServiceProvider::class]);
    }

    /** @return array{path: string, method: string} */
    private function details(string $order, string $operationId): array
    {
        $details = (array) ApiManager::getOperationDetails($operationId);
        $this->assertNotEmpty($details, "[$order] $operationId: ApiManager has no details for it");

        return ['path' => (string) $details['path'], 'method' => strtoupper((string) $details['method'])];
    }

    /** @return list<string> */
    private function denylist(string $order): array
    {
        $denylist = config('llm-client.api_denylist');
        $this->assertIsArray($denylist, "[$order] llm-client.api_denylist is a list");
        $this->assertNotEmpty($denylist, "[$order] llm-client.api_denylist is not empty");

        return $denylist;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function rowsInBothOrders(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $label => [$order]) {
            foreach (PortfolioOperations::ROWS as [$id]) {
                $cases["$label, $id"] = [$order, $id];
            }
        }

        return $cases;
    }

    #[DataProvider('rowsInBothOrders')]
    #[Test]
    public function each_operation_gets_its_recorded_verdict(string $order, string $operationId): void
    {
        $this->bootIn($order);

        $this->assertArrayHasKey($operationId, self::VERDICTS, "premise: $operationId has a recorded verdict");
        $row = PortfolioOperations::row($operationId);
        $details = $this->details($order, $operationId);
        $this->assertSame(
            [$row[1], $row[2]],
            [$details['method'], $details['path']],
            "[$order] premise: $operationId is documented with its recorded method and path"
        );

        $expected = self::VERDICTS[$operationId];
        $verdict = ApiCallValidator::validate($operationId, $details['method'], $details['path']);

        $message = "[$order] $operationId ({$details['method']} {$details['path']}) should be '$expected', got ".json_encode($verdict);
        if (in_array($operationId, self::ROUTE_REFUSED, true)) {
            $message .= ". llm-client's verdict changed; rows 5-7 are refused by the route (G7), a stricter verdict is welcome: update this pin";
        }

        $this->assertSame($expected, $verdict['status'], $message);
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_denylist_holds_the_ten_package_patterns_once_each_and_no_whole_package_pattern(string $order): void
    {
        $this->bootIn($order);
        $denylist = $this->denylist($order);

        $wrong = [];
        foreach (PortfolioOperations::DENYLIST as $pattern) {
            $count = count(array_keys($denylist, $pattern, true));
            if ($count !== 1) {
                $wrong[] = "'$pattern' appears $count times";
            }
        }
        $this->assertSame([], $wrong, "[$order] each package pattern exactly once:\n".implode("\n", $wrong)."\nin ".json_encode($denylist));

        foreach (PortfolioOperations::OLD_WHOLE_PACKAGE_PATTERNS as $pattern) {
            $this->assertNotContains($pattern, $denylist, "[$order] the whole-package pattern '$pattern' would refuse the four offered operations");
        }

        $ours = array_values(array_filter($denylist, fn ($pattern) => is_string($pattern) && str_contains($pattern, 'project-portfolio')));
        $this->assertCount(10, $ours, "[$order] the package contributes exactly ten patterns: ".json_encode($ours));

        foreach (self::SHIPPED_DEFAULTS as $pattern) {
            $this->assertContains($pattern, $denylist, "[$order] shipped default '$pattern' was lost");
        }
        $this->assertSame(['DELETE'], config('llm-client.confirm_methods'), "[$order] the confirmation methods are llm-client's own");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function no_package_pattern_matches_an_offered_operation_with_or_without_the_api_prefix(string $order): void
    {
        $this->bootIn($order);
        $denylist = $this->denylist($order);

        foreach (PortfolioOperations::offeredRows() as [$id]) {
            $template = $this->details($order, $id)['path'];
            $filled = str_replace('{id}', self::UUID, $template);

            foreach ([$template, '/api'.$template, $filled, '/api'.$filled] as $form) {
                $this->assertNull(
                    DenylistMatcher::matchesAny(PortfolioOperations::DENYLIST, $form),
                    "[$order] $id: a recorded package pattern matches '$form'"
                );
                $matched = DenylistMatcher::matchesAny($denylist, $form);
                $this->assertNull($matched, "[$order] $id: the denylist after boot refuses '$form' through '".(string) $matched."'");
            }
        }
    }

    /**
     * Scan-now ids that end the offered path early: the HTTP client drops
     * everything from '?' or '#', so the request lands on pause, resume,
     * pull or move.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function smuggledScanNowIds(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $label => [$order]) {
            foreach ([
                'pause'  => ['pause?', 'pause', 'POST'],
                'resume' => ['resume#', 'resume', 'POST'],
                'pull'   => ['pull?', 'pull', 'POST'],
                'move'   => ['move?', 'move', 'POST'],
            ] as $name => [$suffix, $operation, $method]) {
                $cases["$label, $name"] = [$order, self::UUID.'/'.$suffix, "projectPortfolio.projects.$operation", $method];
            }
        }

        return $cases;
    }

    /**
     * The tool server validates the path after the arguments are put in; a
     * scan-now id that turns the path into pause, resume, pull or move is
     * refused there by the package pattern for that address, in the
     * documented form and in the `/api` form.
     */
    #[DataProvider('smuggledScanNowIds')]
    #[Test]
    public function a_scan_now_whose_id_reaches_another_operation_is_refused_by_that_operations_pattern(string $order, string $id, string $reachedId, string $method): void
    {
        $this->bootIn($order);
        $denylist = $this->denylist($order);

        $details = $this->details($order, 'projectPortfolio.projects.check');
        $path = app(McpToolExecutor::class)->extractArguments(['path' => ['id' => $id]], $details['path'])['path'];

        $sent = '/api'.preg_replace('/[?#].*$/', '', $path);
        $route = Route::getRoutes()->match(Request::create($sent, $method));
        $this->assertSame($reachedId, $route->getName(), "[$order] premise: $method $sent reaches $reachedId");

        foreach ([$path, '/api'.$path] as $form) {
            $verdict = ApiCallValidator::validate('projectPortfolio.projects.check', $details['method'], $form);
            $this->assertSame('reject', $verdict['status'], "[$order] scan now with id '$id' as '$form' reaches $reachedId and should be 'reject', got ".json_encode($verdict));

            $matched = DenylistMatcher::matchesAny($denylist, $form);
            $this->assertContains(
                $matched,
                PortfolioOperations::DENYLIST,
                "[$order] '$form' should be refused by a package pattern for that address, but the denylist matched ".var_export($matched, true)
            );
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function booting_the_package_again_leaves_each_pattern_once(string $order): void
    {
        $this->bootIn($order);

        $this->app->getProvider(ProjectPortfolioServiceProvider::class)->boot();
        $denylist = $this->denylist($order);

        foreach (PortfolioOperations::DENYLIST as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] after a second boot '$pattern' should be in the denylist exactly once: ".json_encode($denylist));
        }
        foreach (self::SHIPPED_DEFAULTS as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] after a second boot the shipped default '$pattern' is there exactly once");
        }
    }
}
