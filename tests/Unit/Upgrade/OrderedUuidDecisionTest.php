<?php

namespace Tests\Unit\Upgrade;

use Carbon\Carbon;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * The ids the framework makes for this package's models stay what the
 * Laravel 11 line makes: a version 4 "COMB" UUID whose first 48 bits are
 * the creation time in units of 10 µs and whose other 74 bits are random,
 * drawn afresh for every id (no counter within one time unit).
 *
 * The models that let the framework make their ids are found by reflection
 * over src/Models and compared with the list decided for, so a model that
 * starts using HasUuids fails here until its ids are decided.
 *
 * Neither generator reads Carbon's test clock (both call microtime()), so
 * no clock is frozen for the id reads: an id is classified by its own
 * prefix against microtime(true) read around its making.
 */
class OrderedUuidDecisionTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    /** The models whose framework-made ids are decided, by class name. */
    private const DECIDED = [
        DescriptionRequest::class,
        ModelTest::class,
    ];

    /**
     * Consecutive same-prefix pairs to collect, and the longest the drawing
     * may go on to find them. The bound is time, not a number of ids: how
     * many ids fall into one 10 µs unit depends on how busy the machine is,
     * so the drawing goes on until the pairs are found. It can still fall
     * short when every CPU is busy and one draw takes longer than the unit
     * itself; then two consecutive draws seldom share a prefix at all.
     */
    private const PAIRS_WANTED = 200;

    private const DRAW_SECONDS_CAP = 60;

    private ?ProjectFixtures $fixtures = null;

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures?->cleanup();
        parent::tearDown();
    }

    /** @return array<string, array{0: class-string<Model>}> */
    public static function models(): array
    {
        return [
            'DescriptionRequest' => [DescriptionRequest::class],
            'ModelTest'          => [ModelTest::class],
        ];
    }

    #[Test]
    public function the_models_that_let_the_framework_make_their_ids_are_exactly_the_decided_ones(): void
    {
        $directory = dirname(__DIR__, 3).'/src/Models';
        $this->assertDirectoryExists($directory, 'premise: the package\'s model directory');

        $found = [];
        foreach (glob($directory.'/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\ProjectPortfolio\\Models\\'.basename($file, '.php');
            $this->assertTrue(class_exists($class), "premise: {$class} loads");
            if (in_array(HasUuids::class, class_uses_recursive($class), true)) {
                $found[] = $class;
            }
        }
        $this->assertGreaterThan(2, count(glob($directory.'/*.php') ?: []), 'premise: the directory holds the package\'s models');

        sort($found);
        $decided = self::DECIDED;
        sort($decided);
        $this->assertSame($decided, $found, 'every model using HasUuids has a decided id kind, and no decided model stopped using it');
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('models')]
    public function a_record_saved_without_an_id_gets_a_comb_id_carrying_the_save_time(string $class): void
    {
        $before = microtime(true);
        $record = $this->saveWithoutId($class);
        $after = microtime(true);

        $id = (string) $record->getKey();
        $this->assertSame($id, (string) DB::table($record->getTable())->value('id'), 'premise: the stored id is the record\'s');
        $this->assertComb($id, $before, $after, 'the id saved through Eloquent');
    }

    #[Test]
    public function a_ledger_row_written_by_the_describe_run_gets_a_comb_id_carrying_the_claim_time(): void
    {
        $this->fixtures = new ProjectFixtures();
        $this->allowRoots($this->fixtures->root());
        $owner = $this->makeUser();
        $dir = $this->fixtures->plainDir('ledger-project');
        file_put_contents($dir.'/README.md', "# A project with something to describe\n");
        $projectId = $this->addAndCheck($dir, $owner);
        [$standIn] = $this->chosenStandIn();
        $this->assertSame(0, DB::table('project_portfolio_description_requests')->count(), 'premise: the ledger is empty');

        Carbon::setTestNow(Carbon::now('UTC')->addMinute()->startOfSecond());
        $before = microtime(true);
        $this->assertSame('queued', $this->describe(), 'premise: the sweep starts a run');
        $this->workUntilEmpty();
        $after = microtime(true);
        $this->assertNoFailedJobs();

        $rows = DB::table('project_portfolio_description_requests')->get();
        $this->assertCount(1, $rows, 'the run counted one request');
        $this->assertSame($projectId, (string) $rows[0]->project_id, 'premise: for the project described');
        $this->assertCount(1, $standIn->requests(), 'premise: the request reached the model');
        $this->assertComb((string) $rows[0]->id, $before, $after, 'the ledger row the describe run wrote');
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('models')]
    public function a_thousand_ids_drawn_at_once_are_distinct(string $class): void
    {
        $model = new $class();
        $ids = [];
        for ($i = 0; $i < 1000; $i++) {
            $ids[] = $model->newUniqueId();
        }

        $this->assertCount(1000, array_unique($ids), 'every id is new');
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('models')]
    public function ids_drawn_within_one_time_unit_have_independent_random_bits(string $class): void
    {
        $model = new $class();
        $pairs = 0;
        $greater = 0;
        $less = 0;
        $drawn = 1;
        $deadline = hrtime(true) + self::DRAW_SECONDS_CAP * 1_000_000_000;
        $previous = $model->newUniqueId();

        while ($pairs < self::PAIRS_WANTED && hrtime(true) < $deadline) {
            $id = $model->newUniqueId();
            $drawn++;
            if (UuidShape::combPrefix($id) === UuidShape::combPrefix($previous)) {
                $pairs++;
                $order = strcmp(UuidShape::randomBits($id), UuidShape::randomBits($previous));
                if ($order > 0) {
                    $greater++;
                } elseif ($order < 0) {
                    $less++;
                }
            }
            $previous = $id;
        }

        $this->assertGreaterThanOrEqual(self::PAIRS_WANTED, $pairs, "premise: {$pairs} consecutive same-prefix pairs found in {$drawn} ids");
        $this->assertGreaterThan(0, $greater, "within one prefix a later id's random bits are sometimes greater ({$greater} greater, {$less} less of {$pairs})");
        $this->assertGreaterThan(0, $less, "within one prefix a later id's random bits are sometimes less ({$greater} greater, {$less} less of {$pairs}): no counter");
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('models')]
    public function a_record_created_with_an_id_keeps_it(string $class): void
    {
        $given = (string) Str::uuid();

        $record = $this->saveWithoutId($class, $given);

        $this->assertSame($given, (string) $record->getKey(), 'the given id is kept');
        $this->assertSame($given, (string) DB::table($record->getTable())->value('id'), 'the given id is stored');
    }

    /**
     * Save one record of $class through Eloquent, with $id when given and
     * without one otherwise.
     *
     * @param class-string<Model> $class
     */
    private function saveWithoutId(string $class, ?string $id = null): Model
    {
        $attributes = match ($class) {
            DescriptionRequest::class => [
                'node_id'    => self::NODE_A,
                'attempt_id' => (string) Str::uuid(),
                'project_id' => (string) Str::uuid(),
                'user_id'    => (string) Str::uuid(),
                'counted_at' => Carbon::now('UTC'),
            ],
            ModelTest::class => [
                'node_id'   => self::NODE_A,
                'user_id'   => (string) Str::uuid(),
                'server_id' => (string) Str::uuid(),
                'model'     => 'model-one',
                'state'     => ModelTest::QUEUED,
                'token'     => (string) Str::uuid(),
                'queued_at' => Carbon::now('UTC'),
            ],
        };
        if ($id !== null) {
            $attributes = ['id' => $id] + $attributes;
        }

        return $class::query()->create($attributes);
    }

    private function assertComb(string $id, float $before, float $after, string $what): void
    {
        $this->assertTrue(Str::isUuid($id), "{$what} ({$id}) is a UUID");
        $this->assertSame(4, UuidShape::versionNibble($id), "{$what} ({$id}) is version 4");
        $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$what} ({$id}) has the RFC 4122 variant");
        $this->assertTrue(
            UuidShape::combPrefixIsNear($id, $before, $after),
            sprintf('%s (%s) carries the time it was made in its first 48 bits (prefix %.5f s, made between %.5f and %.5f)', $what, $id, UuidShape::combPrefix($id) / 100000, $before, $after)
        );
    }
}
