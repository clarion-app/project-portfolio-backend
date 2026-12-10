<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\Jobs\ReindexOperationsJob;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Services\OperationsSearchService;
use ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider;
use Dedoc\Scramble\ScrambleServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\PortfolioOperations;

/**
 * What the assistant finds when it searches for portfolio operations on the
 * production engine: llm-client's real reindex job writes the really
 * generated description into llm-client's migrated `operation_search_index`
 * (MariaDB FULLTEXT), and llm-client's real search reads it back.
 *
 * The providers boot in the node's order: llm-client, the portfolio, then
 * Scramble. llm-client offers operations of its own, so the index holds
 * another package's rows beside the portfolio's, as on a node.
 *
 * Searching for "projects" finds list and show, and "changes" finds the
 * change notes, within the search's default number of results; a word that
 * names what the assistant may not do finds no portfolio operation other
 * than the four it is offered.
 */
#[Group('real-db')]
class AssistantOperationSearchTest extends RealDatabaseTestCase
{
    use GeneratesApiDescription;

    private const PACKAGE = '@clarion-app/project-portfolio';

    /** Words that must find no portfolio row at all. */
    private const NEVER_FOUND = ['remove', 'delete', 'rename', 'model', 'settings'];

    /** The search's default number of results, as llm-client ships it. */
    private const DEFAULT_LIMIT = 10;

    protected array $seedTables = ['operation_search_index'];

    /** The node's order, with the backend's process-wide registries emptied first. */
    protected function getPackageProviders($app): array
    {
        $this->resetBackendStatics();

        return [LlmClientServiceProvider::class, ProjectPortfolioServiceProvider::class, ScrambleServiceProvider::class];
    }

    /**
     * The real reindex over the real description, then the index's
     * portfolio rows keyed by operation id.
     *
     * @return array<string, object>
     */
    private function reindex(): array
    {
        $this->assertReady();
        $this->assertSame(
            self::DEFAULT_LIMIT,
            (int) config('llm-client.operations_search.default_limit'),
            'premise: the search returns llm-client\'s shipped default number of results'
        );

        (new ReindexOperationsJob())->handle();

        $rows = DB::table('operation_search_index')->where('package_name', self::PACKAGE)->get()->keyBy('operation_id')->all();
        $others = DB::table('operation_search_index')->where('package_name', '!=', self::PACKAGE)->count();
        $this->assertGreaterThan(0, $others, 'premise: another package the harness loads has rows in the index');

        return $rows;
    }

    /**
     * The real search with its default limit.
     *
     * @return list<object>
     */
    private function search(string $words): array
    {
        return (new OperationsSearchService())->search($words);
    }

    /**
     * The portfolio rows among $results, keyed by operation id.
     *
     * @param list<object> $results
     * @return array<string, object>
     */
    private static function portfolioResults(array $results): array
    {
        $found = [];
        foreach ($results as $result) {
            if (($result->package_name ?? null) === self::PACKAGE) {
                $found[$result->operationId] = $result;
            }
        }

        return $found;
    }

    /** @param list<object> $results */
    private static function describe(array $results): string
    {
        return json_encode(array_map(static fn (object $r): string => $r->package_name.' '.$r->operationId, $results));
    }

    #[Test]
    public function exactly_the_four_offered_operations_are_in_the_index(): void
    {
        $rows = $this->reindex();

        $expected = array_column(PortfolioOperations::offeredRows(), 0);
        $indexed = array_keys($rows);
        sort($expected);
        sort($indexed);
        $this->assertSame($expected, $indexed, 'the portfolio rows in operation_search_index');

        foreach ($rows as $id => $row) {
            $this->assertSame(PortfolioOperations::OFFERED_SUMMARIES[$id], $row->summary, $id.': the indexed summary');
        }
    }

    #[Test]
    public function searching_for_projects_finds_list_and_show_within_the_default_results(): void
    {
        $this->reindex();

        $results = $this->search('projects');
        $this->assertLessThanOrEqual(self::DEFAULT_LIMIT, count($results), 'the search keeps to its default limit');
        $found = self::portfolioResults($results);

        foreach (['projectPortfolio.projects.index', 'projectPortfolio.projects.show'] as $id) {
            $this->assertArrayHasKey($id, $found, "'projects' finds {$id} within the first ".self::DEFAULT_LIMIT.': '.self::describe($results));
            $this->assertSame(PortfolioOperations::OFFERED_SUMMARIES[$id], $found[$id]->summary, $id.': the summary the search returns');
        }
        $this->assertSame([], array_values(array_diff(array_keys($found), array_column(PortfolioOperations::offeredRows(), 0))), 'only offered operations are found');
    }

    #[Test]
    public function searching_for_changes_finds_the_change_notes_within_the_default_results(): void
    {
        $this->reindex();

        $results = $this->search('changes');
        $this->assertLessThanOrEqual(self::DEFAULT_LIMIT, count($results), 'the search keeps to its default limit');
        $found = self::portfolioResults($results);

        $id = 'projectPortfolio.projects.changeNotes';
        $this->assertArrayHasKey($id, $found, "'changes' finds {$id} within the first ".self::DEFAULT_LIMIT.': '.self::describe($results));
        $this->assertSame(PortfolioOperations::OFFERED_SUMMARIES[$id], $found[$id]->summary, $id.': the summary the search returns');
    }

    #[Test]
    public function a_word_for_what_the_assistant_may_not_do_finds_no_operation_it_is_not_offered(): void
    {
        $this->reindex();

        $offered = array_column(PortfolioOperations::offeredRows(), 0);
        foreach (PortfolioOperations::FORBIDDEN_SEARCH_WORDS as $word) {
            $results = (new OperationsSearchService())->search($word, null, 1000);
            $found = array_keys(self::portfolioResults($results));

            $this->assertSame(
                [],
                array_values(array_diff($found, $offered)),
                "'{$word}' finds only portfolio operations the assistant is offered: ".self::describe($results)
            );
            if (in_array($word, self::NEVER_FOUND, true)) {
                $this->assertSame([], $found, "'{$word}' finds no portfolio operation: ".self::describe($results));
            }
        }
    }
}
