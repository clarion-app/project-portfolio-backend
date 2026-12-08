<?php

namespace Tests\Feature\Assistant;

use ClarionApp\ProjectPortfolio\Assistant\AssistantOffering;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * Q-X1 (first part): with Scramble present, the package registers the
 * offering transformer, and it hides every operation under the package
 * prefix — a route the test registers appears in the generated document
 * without a summary, so ApiManager (which keeps only operations with a
 * summary) offers nothing. AssistantOffering::ALLOWED is empty until the
 * offering is widened in a later task.
 */
class AssistantOfferingTest extends TestCase
{
    use GeneratesApiDescription;

    #[DataProvider('bootOrders')]
    #[Test]
    public function a_route_under_the_package_prefix_appears_in_the_document_without_a_summary(string $order): void
    {
        $this->useBootOrder($order);

        Route::get('api/clarion-app/project-portfolio/test-op', [TestOpController::class, 'show']);

        $testOp = null;
        foreach ($this->projectPortfolioOperations() as $operation) {
            if ($operation['path'] === self::PACKAGE_PATH.'/test-op' && $operation['method'] === 'GET') {
                $testOp = $operation;
            }
        }

        $this->assertNotNull($testOp, "[$order] the test route is in the generated document");
        // The transformer sets the summary to '', and Scramble's serialiser
        // drops empty summaries, so a removed summary is an absent key (null
        // through the helper) — not an empty string.
        $this->assertNull($testOp['summary'], "[$order] its summary is removed by the offering rule");
    }

    #[Test]
    public function the_allowed_list_is_empty(): void
    {
        $this->assertSame([], AssistantOffering::ALLOWED, 'nothing is offered to the assistant until the offering is widened');
    }
}

/** A controller the test registers; its docblock summary would be offered
 *  to the assistant without the offering rule. */
class TestOpController
{
    /**
     * A test operation the offering rule must hide from the assistant
     */
    public function show(): array
    {
        return [];
    }
}
