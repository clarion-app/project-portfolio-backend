<?php

namespace Tests\Feature\Assistant;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\PortfolioOperations;
use Tests\TestCase;

/**
 * The pin on what the assistant is offered of the portfolio, read from the
 * really generated API description and through the real offering rules
 * (ApiManager::getOperations() and getPackageOperations()), in both boot
 * orders.
 *
 * Exactly four operations are offered (list, show, change notes, scan now),
 * each with its fixed summary. The other seventeen stay documented for people,
 * without a summary, with a description that opens with a plain sentence and
 * closes with "Not offered to the assistant.". A route added later under the
 * package prefix is hidden until it is deliberately offered.
 *
 * Every expectation comes from Tests\Support\PortfolioOperations, written out
 * as literals; nothing here reads the package's own constants or docblocks.
 */
class AssistantOfferingTest extends TestCase
{
    use GeneratesApiDescription;

    private const ID_PREFIX = 'projectPortfolio.';

    /** A project id to fill into path templates when matching routes. */
    private const SAMPLE_ID = '0b6f3f0e-5d47-4c5b-9a3e-2f7d4f1c8a21';

    /** Reason codes the portfolio answers with; none may appear in a summary. */
    private const REASON_CODES = [
        'not_on_this_node',
        'needs_re_add',
        'not_offered_to_assistant',
        'already_held_here',
        'pulling_off_node',
        'pulling_off',
        'not_git',
        'invalid_cursor',
    ];

    /** Words no offered summary may contain. */
    private const NEVER_IN_A_SUMMARY = ['remove', 'delete', 'rename', 'settings', 'model'];

    /** Words only the scan-now summary may contain (it says it does not do them). */
    private const ONLY_IN_SCAN_NOW = ['add', 'move', 'pull', 'pause'];

    private const SCAN_NOW = 'projectPortfolio.projects.check';

    /** What the list and show summaries must name, as whole words or phrases. */
    private const LIST_AND_SHOW_FACTS = [
        'last change',
        'branch',
        'uncommitted',
        'languages',
        'activity state',
        'active',
        'quiet',
        'dormant',
        'description',
        'latest change note',
        'paused',
        'missing',
        'summary',
    ];

    // ---------------------------------------------------------------
    // exactly the twenty-three operations
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_description_holds_exactly_the_twenty_three_portfolio_operations(string $order): void
    {
        $this->useBootOrder($order);

        $actual = [];
        foreach ($this->projectPortfolioOperations() as $operation) {
            $actual[] = $this->rowKey((string) $operation['operationId'], $operation['method'], $operation['path']);
        }

        $expected = [];
        foreach (PortfolioOperations::ROWS as [$id, $method, $path]) {
            $expected[] = $this->rowKey($id, $method, $path);
        }

        $extra = array_values(array_diff($actual, $expected));
        $missing = array_values(array_diff($expected, $actual));

        $this->assertSame(
            [[], []],
            [$extra, $missing],
            "[$order] portfolio operations in the description: extra or changed = [".implode('; ', $extra)
                .'], missing or changed = ['.implode('; ', $missing).']'
        );
        $this->assertCount(23, $actual, "[$order] the description holds twenty-three portfolio operations, no more, no fewer");
    }

    // ---------------------------------------------------------------
    // exactly the four offered, with their summaries
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_offered_list_holds_exactly_the_four_with_their_summaries(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertExactlyTheFour($this->offered(), "$order, ApiManager::getOperations()");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_package_list_holds_exactly_the_four_with_their_summaries(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertExactlyTheFour($this->offeredForPackage(), "$order, getPackageOperations('@clarion-app/project-portfolio')");
    }

    // ---------------------------------------------------------------
    // the seventeen not offered: no summary, a plain first sentence, the closing mark
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_operation_not_offered_has_its_first_sentence_and_the_closing_mark_and_no_summary(string $order): void
    {
        $this->useBootOrder($order);

        $byId = $this->byId($this->projectPortfolioOperations());
        $general = $this->portfolioIds($this->offered(), allowEmpty: true);
        $package = $this->portfolioIds($this->offeredForPackage(), allowEmpty: true);

        foreach (PortfolioOperations::notOfferedRows() as [$id]) {
            $this->assertArrayHasKey($id, $byId, "[$order] $id is missing from the description");
            $operation = $byId[$id];

            $this->assertNull($operation['summary'], "[$order] $id still has a summary the assistant would be offered");
            $this->assertNotContains($id, $general, "[$order] $id is offered by ApiManager::getOperations()");
            $this->assertNotContains($id, $package, "[$order] $id is offered by getPackageOperations()");

            $description = (string) $operation['description'];
            $this->assertStringStartsWith(
                PortfolioOperations::FIRST_SENTENCES[$id],
                $description,
                "[$order] $id: the description does not open with its plain first sentence"
            );
            $this->assertStringEndsWith(
                PortfolioOperations::NOT_OFFERED_MARK,
                rtrim($description),
                "[$order] $id: the description does not close with the not-offered mark"
            );
            $this->assertSame(
                1,
                substr_count($description, PortfolioOperations::NOT_OFFERED_MARK),
                "[$order] $id: the not-offered mark must appear exactly once"
            );
        }
    }

    // ---------------------------------------------------------------
    // ids: distinct, prefixed, once in the whole description, = route name
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function every_id_is_distinct_prefixed_unique_in_the_description_and_equals_its_route_name(string $order): void
    {
        $this->useBootOrder($order);

        $description = $this->description();
        $occurrences = [];
        foreach ($description['paths'] ?? [] as $methods) {
            foreach ($methods as $details) {
                if (! is_array($details) || ! isset($details['operationId'])) {
                    continue;
                }
                $occurrences[$details['operationId']] = ($occurrences[$details['operationId']] ?? 0) + 1;
            }
        }
        $this->assertNotEmpty($occurrences, "[$order] premise: the description has operations");

        $ids = array_column(PortfolioOperations::ROWS, 0);
        $this->assertSame($ids, array_values(array_unique($ids)), "[$order] the recorded ids are distinct");

        foreach (PortfolioOperations::ROWS as [$id, $method, $path]) {
            $this->assertStringStartsWith(self::ID_PREFIX, $id, "[$order] $id does not start with ".self::ID_PREFIX);
            $this->assertSame(1, $occurrences[$id] ?? 0, "[$order] $id must appear exactly once in the whole description");

            $url = str_replace(['{id}', '{setting}', '{key}'], [self::SAMPLE_ID, PortfolioOperations::SAMPLE_SETTING, PortfolioOperations::SAMPLE_KEY], '/api'.$path);
            $route = Route::getRoutes()->match(Request::create($url, $method));
            $this->assertSame($id, $route->getName(), "[$order] $method $url is served by a route whose name is not $id");
        }
    }

    // ---------------------------------------------------------------
    // the offered summaries meet the wording rules
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function every_offered_summary_meets_the_wording_rules(string $order): void
    {
        $this->useBootOrder($order);

        $byId = $this->byId($this->projectPortfolioOperations());

        foreach (PortfolioOperations::offeredRows() as [$id]) {
            $this->assertArrayHasKey($id, $byId, "[$order] $id is missing from the description");
            $summary = (string) $byId[$id]['summary'];

            $this->assertNotSame('', $summary, "[$order] $id has no summary, so the assistant is not offered it");
            $this->assertSame(PortfolioOperations::OFFERED_SUMMARIES[$id], $summary, "[$order] $id: the summary differs from the recorded one");
            $this->assertStringNotContainsString("\n", $summary, "[$order] $id: the summary spans more than one line");
            $this->assertLessThanOrEqual(300, mb_strlen($summary), "[$order] $id: the summary is longer than 300 characters");
            $this->assertStringNotContainsStringIgnoringCase('resource', $summary, "[$order] $id: 'resource' hides the operation from the assistant");

            foreach (['FR-', 'SC-', 'contracts/', 'research', 'data-model', '.md', '§', '/projects', '\\'] as $reference) {
                $this->assertStringNotContainsString($reference, $summary, "[$order] $id: the summary contains the developer reference '$reference'");
            }
            $this->assertDoesNotMatchRegularExpression('/\b[1-5]\d\d\b/', $summary, "[$order] $id: the summary names an HTTP status");
            $this->assertDoesNotMatchRegularExpression('/\w(Controller|Resource|Request)\b/', $summary, "[$order] $id: the summary names a class");
            foreach (self::REASON_CODES as $code) {
                $this->assertStringNotContainsString($code, $summary, "[$order] $id: the summary contains the reason code '$code'");
            }

            $words = $this->words($summary);
            foreach (self::NEVER_IN_A_SUMMARY as $word) {
                $this->assertNotContains($word, $words, "[$order] $id: the summary contains the word '$word'");
            }
            if ($id !== self::SCAN_NOW) {
                foreach (self::ONLY_IN_SCAN_NOW as $word) {
                    $this->assertNotContains($word, $words, "[$order] $id: only the scan-now summary may contain the word '$word'");
                }
            }
        }

        foreach (['projectPortfolio.projects.index', 'projectPortfolio.projects.show'] as $id) {
            $summary = (string) $byId[$id]['summary'];
            foreach (self::LIST_AND_SHOW_FACTS as $fact) {
                $this->assertTrue($this->hasPhrase($summary, $fact), "[$order] $id: the summary does not name '$fact'");
            }
            $this->assertTrue(
                $this->hasPhrase($summary, 'waiting') || $this->hasPhrase($summary, 'pending'),
                "[$order] $id: the summary does not say the summary may be pending"
            );
        }

        $notes = (string) $byId['projectPortfolio.projects.changeNotes']['summary'];
        foreach (['dated', 'changes', 'notes'] as $word) {
            $this->assertTrue($this->hasPhrase($notes, $word), "[$order] change notes: the summary does not contain the word '$word'");
        }

        $scan = (string) $byId[self::SCAN_NOW]['summary'];
        foreach (['already added', 'schedule', 'does not add move pull pause'] as $phrase) {
            $this->assertTrue($this->hasPhrase($scan, $phrase), "[$order] scan now: the summary does not say '$phrase'");
        }
    }

    // ---------------------------------------------------------------
    // the rename accepts only a name (there is no scan-interval operation)
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_rename_request_body_has_exactly_the_property_name(string $order): void
    {
        $this->useBootOrder($order);

        $description = $this->description();
        $row = PortfolioOperations::row('projectPortfolio.projects.update');
        $details = $description['paths'][$row[2]][strtolower($row[1])] ?? null;
        $this->assertIsArray($details, "[$order] {$row[1]} {$row[2]} is missing from the description");

        $schema = $details['requestBody']['content']['application/json']['schema'] ?? null;
        $this->assertIsArray($schema, "[$order] {$row[0]} documents no JSON request body");
        $schema = $this->resolve($description, $schema);

        $this->assertSame(
            ['name'],
            array_keys($schema['properties'] ?? []),
            "[$order] {$row[0]} must accept only 'name'; a new field (for example a scan interval) needs a decision about the assistant"
        );
    }

    // ---------------------------------------------------------------
    // default deny for a route added later
    // ---------------------------------------------------------------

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

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function addedRoutes(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $label => [$order]) {
            $cases["$label, named"] = [$order, 'projectPortfolio.projects.extra'];
            $cases["$label, unnamed"] = [$order, null];
        }

        return $cases;
    }

    #[DataProvider('addedRoutes')]
    #[Test]
    public function a_route_added_later_is_documented_marked_and_not_offered(string $order, ?string $name): void
    {
        $this->useBootOrder($order);

        $route = Route::post('api/clarion-app/project-portfolio/extra-op', [TestOpController::class, 'extra']);
        if ($name !== null) {
            $route->name($name);
        }
        Route::getRoutes()->refreshNameLookups();

        $added = null;
        foreach ($this->projectPortfolioOperations() as $operation) {
            if ($operation['path'] === self::PACKAGE_PATH.'/extra-op' && $operation['method'] === 'POST') {
                $added = $operation;
            }
        }

        $label = $name ?? 'unnamed';
        $this->assertNotNull($added, "[$order, $label] the added route is in the generated document");
        if ($name !== null) {
            $this->assertSame($name, $added['operationId'], "[$order, $label] the added route's id is its name");
        }
        $this->assertNull($added['summary'], "[$order, $label] the added route keeps a summary the assistant would be offered");
        $this->assertStringEndsWith(
            PortfolioOperations::NOT_OFFERED_MARK,
            rtrim((string) $added['description']),
            "[$order, $label] the added route's description does not close with the not-offered mark"
        );

        $id = (string) $added['operationId'];
        $this->assertNotSame('', $id, "[$order, $label] premise: the added route has an id");
        $this->assertNotContains($id, array_column($this->offered(), 'operationId'), "[$order, $label] the added route is offered by ApiManager::getOperations()");
        $this->assertNotContains($id, array_column($this->offeredForPackage(), 'operationId'), "[$order, $label] the added route is offered by getPackageOperations()");
    }

    // ---------------------------------------------------------------
    // generating twice does not mark twice
    // ---------------------------------------------------------------

    #[DataProvider('bootOrders')]
    #[Test]
    public function generating_the_description_twice_marks_each_operation_once(string $order): void
    {
        $this->useBootOrder($order);

        $this->description();
        $byId = $this->byId($this->projectPortfolioOperations($this->description()));

        foreach (PortfolioOperations::notOfferedRows() as [$id]) {
            $this->assertArrayHasKey($id, $byId, "[$order] $id is missing from the second description");
            $this->assertSame(
                1,
                substr_count((string) $byId[$id]['description'], PortfolioOperations::NOT_OFFERED_MARK),
                "[$order] $id: after a second generation the not-offered mark must appear exactly once"
            );
        }
        foreach (PortfolioOperations::offeredRows() as [$id]) {
            $this->assertSame(
                PortfolioOperations::OFFERED_SUMMARIES[$id],
                $byId[$id]['summary'] ?? null,
                "[$order] $id: after a second generation the summary differs from the recorded one"
            );
        }
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    private function assertExactlyTheFour(array $offered, string $label): void
    {
        $summaries = [];
        foreach ($offered as $operation) {
            $id = (string) ($operation['operationId'] ?? '');
            if (str_starts_with($id, self::ID_PREFIX)) {
                $summaries[$id] = (string) ($operation['summary'] ?? '');
            }
        }

        $expected = array_column(PortfolioOperations::offeredRows(), 0);
        $extra = array_values(array_diff(array_keys($summaries), $expected));
        $missing = array_values(array_diff($expected, array_keys($summaries)));

        $this->assertSame(
            [[], []],
            [$extra, $missing],
            "[$label] offered portfolio operations: offered outside the four = [".implode(', ', $extra)
                .'], missing of the four = ['.implode(', ', $missing).']'
        );

        foreach ($expected as $id) {
            $this->assertSame(PortfolioOperations::OFFERED_SUMMARIES[$id], $summaries[$id], "[$label] $id is offered with a summary other than the recorded one");
        }
    }

    private function rowKey(string $id, string $method, string $path): string
    {
        return strtoupper($method).' '.$path.' '.$id;
    }

    /**
     * @param list<array{method: string, path: string, operationId: ?string, summary: ?string, description: ?string}> $operations
     * @return array<string, array{method: string, path: string, operationId: ?string, summary: ?string, description: ?string}>
     */
    private function byId(array $operations): array
    {
        $this->assertNotEmpty($operations, 'premise: the description holds portfolio operations');

        $byId = [];
        foreach ($operations as $operation) {
            $byId[(string) $operation['operationId']] = $operation;
        }

        return $byId;
    }

    /** @return list<string> the portfolio ids in an offered list */
    private function portfolioIds(array $offered, bool $allowEmpty = false): array
    {
        $ids = [];
        foreach ($offered as $operation) {
            $id = (string) ($operation['operationId'] ?? '');
            if (str_starts_with($id, self::ID_PREFIX)) {
                $ids[] = $id;
            }
        }
        if (! $allowEmpty) {
            $this->assertNotEmpty($ids, 'premise: the offered list names portfolio operations');
        }

        return $ids;
    }

    /**
     * The words of a text as the search's full-text parser splits it: on
     * every character that is not a letter or a digit, case-insensitive.
     *
     * @return list<string>
     */
    private function words(string $text): array
    {
        return array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [],
            static fn (string $word): bool => $word !== ''
        ));
    }

    /** Whether the text holds the phrase as consecutive whole words. */
    private function hasPhrase(string $text, string $phrase): bool
    {
        $haystack = ' '.implode(' ', $this->words($text)).' ';
        $needle = ' '.implode(' ', $this->words($phrase)).' ';

        return str_contains($haystack, $needle);
    }

    private function resolve(array $description, array $schema): array
    {
        if (isset($schema['$ref']) && str_starts_with((string) $schema['$ref'], '#/components/schemas/')) {
            $name = substr((string) $schema['$ref'], strlen('#/components/schemas/'));
            $resolved = $description['components']['schemas'][$name] ?? null;
            $this->assertIsArray($resolved, "the request body refers to the missing schema $name");

            return $resolved;
        }

        return $schema;
    }
}

/** A controller the tests register under the package prefix. */
class TestOpController
{
    /**
     * A test operation the offering rule must hide from the assistant
     */
    public function show(): array
    {
        return [];
    }

    /**
     * Do something new to the owner's projects
     *
     * A route the package might add later; it is hidden until it is
     * deliberately offered.
     */
    public function extra(): array
    {
        return [];
    }
}
