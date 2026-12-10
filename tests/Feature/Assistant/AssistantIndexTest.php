<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\LlmClient\Jobs\ReindexOperationsJob;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\LlmClientTables;
use Tests\Support\PortfolioOperations;
use Tests\TestCase;

/**
 * What the assistant's operation search index holds for the portfolio after
 * llm-client's real reindex job has run over the really generated
 * description: exactly the four offered operations, each with its summary,
 * with the words a person would search for and none of the words that name
 * what the assistant may not do. llm-client is loaded too, so the index also
 * holds another package's rows, which must come out as that package offers
 * them.
 *
 * The search itself (MariaDB FULLTEXT) is pinned in the real-database suite.
 */
class AssistantIndexTest extends TestCase
{
    use GeneratesApiDescription;

    private const PACKAGE = '@clarion-app/project-portfolio';

    /** Words no indexed portfolio row may contain. */
    private const NEVER_INDEXED = ['remove', 'delete', 'rename', 'settings', 'model'];

    /**
     * Boot in the given order with llm-client loaded, run the real reindex,
     * and return the portfolio's rows keyed by operation id.
     *
     * @return array<string, object>
     */
    private function reindexed(string $order): array
    {
        $this->useBootOrder($order, [LlmClientServiceProvider::class]);
        LlmClientTables::declareOperationSearchIndex();

        (new ReindexOperationsJob())->handle();

        $byPackage = DB::table('operation_search_index')->where('package_name', self::PACKAGE)->orderBy('operation_id')->get();
        $byPath = DB::table('operation_search_index')
            ->where(function ($query) {
                $query->where('path', self::PACKAGE_PATH)->orWhere('path', 'like', self::PACKAGE_PATH.'/%');
            })
            ->orderBy('operation_id')
            ->get();

        $this->assertSame(
            $byPackage->pluck('operation_id')->all(),
            $byPath->pluck('operation_id')->all(),
            "[$order] the rows selected by package name and by path under ".self::PACKAGE_PATH.' differ'
        );

        return $byPackage->keyBy('operation_id')->all();
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function exactly_the_four_offered_operations_are_indexed(string $order): void
    {
        $rows = $this->reindexed($order);

        $indexed = array_keys($rows);
        $expected = array_column(PortfolioOperations::offeredRows(), 0);
        $extra = array_values(array_diff($indexed, $expected));
        $missing = array_values(array_diff($expected, $indexed));

        $this->assertSame(
            [[], []],
            [$extra, $missing],
            "[$order] indexed portfolio operations: indexed outside the four = [".implode(', ', $extra)
                .'], missing of the four = ['.implode(', ', $missing).']'
        );
        $this->assertCount(4, $rows, "[$order] the index holds four portfolio rows");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_indexed_row_carries_its_summary_within_the_column_length(string $order): void
    {
        $rows = $this->reindexed($order);

        foreach (PortfolioOperations::offeredRows() as [$id, $method, $path]) {
            $this->assertArrayHasKey($id, $rows, "[$order] $id has no row in operation_search_index");
            $row = $rows[$id];

            $this->assertSame(PortfolioOperations::OFFERED_SUMMARIES[$id], $row->summary, "[$order] $id: the indexed summary differs from the recorded one");
            $this->assertLessThanOrEqual(500, mb_strlen((string) $row->summary), "[$order] $id: the summary does not fit VARCHAR(500)");
            $this->assertSame($method, $row->method, "[$order] $id: the indexed method");
            $this->assertSame($path, $row->path, "[$order] $id: the indexed path");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function searchable_text_holds_the_words_a_person_would_search_for_and_none_it_must_not(string $order): void
    {
        $rows = $this->reindexed($order);

        foreach (PortfolioOperations::offeredRows() as [$id]) {
            $this->assertArrayHasKey($id, $rows, "[$order] $id has no row in operation_search_index");
            $words = $this->words((string) $rows[$id]->searchable_text);

            $this->assertContains('projects', $words, "[$order] $id: searchable_text lacks the word 'projects'");
            foreach (self::NEVER_INDEXED as $word) {
                $this->assertNotContains($word, $words, "[$order] $id: searchable_text contains the word '$word'");
            }
        }

        $notes = 'projectPortfolio.projects.changeNotes';
        $this->assertContains('changes', $this->words((string) $rows[$notes]->searchable_text), "[$order] $notes: searchable_text lacks the word 'changes'");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_rows_of_the_other_packages_are_indexed_as_those_packages_offer_them(string $order): void
    {
        $this->reindexed($order);

        $others = array_values(array_filter(
            array_keys(ClarionPackageServiceProvider::getPackageDescriptions()),
            static fn (string $package): bool => $package !== self::PACKAGE
        ));
        $this->assertNotEmpty($others, "[$order] premise: another package is loaded");

        $expectedCount = 0;
        foreach ($others as $package) {
            $short = substr((string) strrchr('/'.$package, '/'), 1);
            $expected = array_values(array_unique(array_merge(
                array_column(ClarionPackageServiceProvider::getPackageOperations($package), 'operationId'),
                array_map(static fn ($key): string => $short.'_'.$key, array_keys(ClarionPackageServiceProvider::getCustomPrompts($package)))
            )));
            sort($expected);
            $expectedCount += count($expected);

            $indexed = DB::table('operation_search_index')->where('package_name', $package)->orderBy('operation_id')->pluck('operation_id')->all();
            sort($indexed);

            $this->assertSame($expected, $indexed, "[$order] $package: its indexed rows differ from what it offers");
        }

        $this->assertGreaterThan(0, $expectedCount, "[$order] premise: another package has rows in the index");
        $this->assertSame(
            $expectedCount,
            DB::table('operation_search_index')->where('package_name', '!=', self::PACKAGE)->count(),
            "[$order] the number of other packages' rows in the index"
        );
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
}
