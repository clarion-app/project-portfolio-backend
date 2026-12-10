<?php

namespace Tests\Feature\Assistant;

use ClarionApp\ProjectPortfolio\Assistant\AssistantOffering;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * With Scramble present, the package registers the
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

    /**
     * Every real route of the package (index, store, show, update, and
     * later ones as they land) is in the generated document without a summary,
     * so ApiManager offers nothing.
     */
    #[Test]
    public function every_package_route_is_in_the_document_without_a_summary(): void
    {
        $this->useBootOrder(self::NODE_ORDER);

        $operations = $this->projectPortfolioOperations();

        // The Phase 3 routes (index, store, show, update) must all be present;
        // "at least" so later routes do not break this.
        $this->assertGreaterThanOrEqual(
            4,
            count($operations),
            'the package routes (index, store, show, update) are in the generated document'
        );

        foreach ($operations as $operation) {
            $this->assertNull($operation['summary'], "{$operation['method']} {$operation['path']} has no summary");
        }
    }

    /**
     * Both denylist patterns are present and cover each route's path —
     * the api-prefixed pattern matches the full route path, the bare pattern
     * the route path in its bare form.
     */
    #[Test]
    public function the_denylist_patterns_match_each_package_route_path(): void
    {
        $this->useBootOrder(self::NODE_ORDER);

        $denylist = config('llm-client.api_denylist');
        $this->assertContains('/clarion-app/project-portfolio*', $denylist, 'the bare package pattern');
        $this->assertContains('/api/clarion-app/project-portfolio*', $denylist, 'the api-prefixed package pattern');

        $this->assertTrue(
            fnmatch('/api/clarion-app/project-portfolio*', '/api/clarion-app/project-portfolio/projects'),
            'the api-prefixed pattern matches the route path'
        );
        $this->assertTrue(
            fnmatch('/clarion-app/project-portfolio*', '/clarion-app/project-portfolio/projects'),
            'the bare pattern matches the route path in its bare form'
        );
    }

    /**
     * The move operation is named explicitly
     * (`projectPortfolio.projects.move`), has no summary, and its path matches
     * both denylist patterns.
     */
    #[Test]
    public function the_move_operation_is_named_without_a_summary_and_matches_the_denylist(): void
    {
        $this->useBootOrder(self::NODE_ORDER);

        $move = null;
        foreach ($this->projectPortfolioOperations() as $operation) {
            if ($operation['operationId'] === 'projectPortfolio.projects.move') {
                $move = $operation;
            }
        }

        $this->assertNotNull($move, 'the move operation is in the generated document');
        $this->assertSame(self::PACKAGE_PATH.'/projects/{id}/move', $move['path'], 'the move path');
        $this->assertSame('POST', $move['method'], 'the move is a POST');
        $this->assertNull($move['summary'], 'the move has no summary (hidden from the assistant)');

        $denylist = config('llm-client.api_denylist');
        $this->assertTrue(
            fnmatch('/api/clarion-app/project-portfolio*', '/api/clarion-app/project-portfolio/projects/{id}/move'),
            'the api-prefixed pattern matches the move path'
        );
        $this->assertTrue(
            fnmatch('/clarion-app/project-portfolio*', '/clarion-app/project-portfolio/projects/{id}/move'),
            'the bare pattern matches the move path in its bare form'
        );
    }

    /**
     * The change-notes listing is named explicitly
     * (`projectPortfolio.projects.changeNotes`), is in the document without a
     * summary, and its path matches both denylist patterns, so a later
     * widening of the offering cannot expose it unnoticed.
     */
    #[Test]
    public function the_change_notes_operation_is_named_without_a_summary_and_matches_the_denylist(): void
    {
        $this->useBootOrder(self::NODE_ORDER);

        $found = null;
        foreach ($this->projectPortfolioOperations() as $operation) {
            if ($operation['operationId'] === 'projectPortfolio.projects.changeNotes') {
                $found = $operation;
            }
        }

        $this->assertNotNull($found, 'the change-notes operation is in the generated document');
        $this->assertSame(self::PACKAGE_PATH.'/projects/{id}/change-notes', $found['path'], 'the change-notes path');
        $this->assertSame('GET', $found['method'], 'the change-notes listing is a GET');
        $this->assertNull($found['summary'], 'it has no summary (hidden from the assistant)');

        $denylist = config('llm-client.api_denylist');
        $this->assertContains('/clarion-app/project-portfolio*', $denylist, 'the bare package pattern');
        $this->assertContains('/api/clarion-app/project-portfolio*', $denylist, 'the api-prefixed package pattern');
        $this->assertTrue(
            fnmatch('/api/clarion-app/project-portfolio*', '/api'.self::PACKAGE_PATH.'/projects/{id}/change-notes'),
            'the api-prefixed pattern matches the change-notes path'
        );
        $this->assertTrue(
            fnmatch('/clarion-app/project-portfolio*', self::PACKAGE_PATH.'/projects/{id}/change-notes'),
            'the bare pattern matches the change-notes path in its bare form'
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> operationId, method, path */
    public static function settingsOperations(): array
    {
        return [
            'show'       => ['projectPortfolio.settings.show', 'GET', '/settings/analysis-model'],
            'update'     => ['projectPortfolio.settings.update', 'PUT', '/settings/analysis-model'],
            'clear'      => ['projectPortfolio.settings.clear', 'DELETE', '/settings/analysis-model'],
            'test'       => ['projectPortfolio.settings.test', 'POST', '/settings/analysis-model/test'],
            'testResult' => ['projectPortfolio.settings.testResult', 'GET', '/settings/analysis-model/test'],
        ];
    }

    /**
     * Each of the five analysis model operations is named explicitly,
     * is in the document without a summary, and its path matches both
     * denylist patterns, so a later narrowing of the offering cannot expose
     * them unnoticed.
     */
    #[DataProvider('settingsOperations')]
    #[Test]
    public function each_settings_operation_is_named_without_a_summary_and_matches_the_denylist(string $id, string $method, string $path): void
    {
        $this->useBootOrder(self::NODE_ORDER);

        $found = null;
        foreach ($this->projectPortfolioOperations() as $operation) {
            if ($operation['operationId'] === $id) {
                $found = $operation;
            }
        }

        $this->assertNotNull($found, "{$id} is in the generated document");
        $this->assertSame(self::PACKAGE_PATH.$path, $found['path'], "{$id} path");
        $this->assertSame($method, $found['method'], "{$id} method");
        $this->assertNull($found['summary'], "{$id} has no summary (hidden from the assistant)");

        $denylist = config('llm-client.api_denylist');
        $this->assertContains('/clarion-app/project-portfolio*', $denylist, 'the bare package pattern');
        $this->assertContains('/api/clarion-app/project-portfolio*', $denylist, 'the api-prefixed package pattern');
        $this->assertTrue(fnmatch('/api/clarion-app/project-portfolio*', '/api'.self::PACKAGE_PATH.$path), "the api-prefixed pattern matches {$id}");
        $this->assertTrue(fnmatch('/clarion-app/project-portfolio*', self::PACKAGE_PATH.$path), "the bare pattern matches {$id}");
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> operationId, method, path */
    public static function pullOperations(): array
    {
        return [
            'pulling' => ['projectPortfolio.projects.pulling', 'PUT', '/projects/{id}/pulling'],
            'pull'    => ['projectPortfolio.projects.pull', 'POST', '/projects/{id}/pull'],
        ];
    }

    /**
     * The pull switch and Pull now are named explicitly, are in the
     * document without a summary, nothing is offered, and both denylist
     * patterns match both paths, so a later widening of the offering
     * cannot expose them unnoticed.
     */
    #[DataProvider('pullOperations')]
    #[Test]
    public function each_pull_operation_is_named_without_a_summary_and_matches_the_denylist(string $id, string $method, string $path): void
    {
        $this->useBootOrder(self::NODE_ORDER);

        $found = null;
        foreach ($this->projectPortfolioOperations() as $operation) {
            if ($operation['operationId'] === $id) {
                $found = $operation;
            }
        }

        $this->assertNotNull($found, "{$id} is in the generated document");
        $this->assertSame(self::PACKAGE_PATH.$path, $found['path'], "{$id} path");
        $this->assertSame($method, $found['method'], "{$id} method");
        $this->assertNull($found['summary'], "{$id} has no summary (hidden from the assistant)");
        $this->assertSame([], AssistantOffering::ALLOWED, 'nothing is offered to the assistant');

        $denylist = config('llm-client.api_denylist');
        $this->assertContains('/clarion-app/project-portfolio*', $denylist, 'the bare package pattern');
        $this->assertContains('/api/clarion-app/project-portfolio*', $denylist, 'the api-prefixed package pattern');
        $this->assertTrue(fnmatch('/api/clarion-app/project-portfolio*', '/api'.self::PACKAGE_PATH.$path), "the api-prefixed pattern matches {$id}");
        $this->assertTrue(fnmatch('/clarion-app/project-portfolio*', self::PACKAGE_PATH.$path), "the bare pattern matches {$id}");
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
