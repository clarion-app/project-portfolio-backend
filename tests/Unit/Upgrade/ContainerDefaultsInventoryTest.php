<?php

namespace Tests\Unit\Upgrade;

use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModel;
use ClarionApp\ProjectPortfolio\Analysis\ModelCatalog;
use ClarionApp\ProjectPortfolio\Describe\DescribeOutcome;
use ClarionApp\ProjectPortfolio\Notes\NoteBase;
use ClarionApp\ProjectPortfolio\Notes\NoteMaterial;
use ClarionApp\ProjectPortfolio\Notes\NoteMaterialOutcome;
use ClarionApp\ProjectPortfolio\Notes\NoteOutcome;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SourceClassScan;
use Tests\TestCase;

/**
 * The methods the container may call with injected arguments (constructors,
 * handle(), __invoke() and controller actions) that have a parameter typed
 * with a class, interface or enum and defaulting to null. Laravel 11's
 * container built such a parameter whenever it could; later lines pass
 * null. So each one is decided before it exists: a new one fails here until
 * it is.
 *
 * The decided entries:
 * - the private constructors of NoteOutcome, NoteMaterialOutcome and
 *   DescribeOutcome. These value objects are built only by their own static
 *   constructors, never by the container, so the framework line makes no
 *   difference to them;
 * - AnalysisDispatcher's constructor. Its analysis model defaults to null,
 *   which makes the dispatcher resolve the current AnalysisModel from the
 *   container each time it decides. The service provider binds the
 *   dispatcher to one built with no argument, so the container never
 *   chooses that parameter on any line; the second test shows the resolved
 *   dispatcher behaves that way.
 *
 * The inventory is found by reflection over every class under src/; no
 * method of it is called.
 */
class ContainerDefaultsInventoryTest extends TestCase
{
    use SourceClassScan;

    #[Test]
    public function the_container_called_parameters_with_a_null_class_default_are_exactly_the_decided_ones(): void
    {
        $this->assertSame(
            [
                ['class' => AnalysisDispatcher::class, 'method' => '__construct', 'visibility' => 'public', 'parameter' => 'analysisModel', 'position' => 0, 'type' => AnalysisModel::class],
                ['class' => DescribeOutcome::class, 'method' => '__construct', 'visibility' => 'private', 'parameter' => 'failureKind', 'position' => 3, 'type' => OneShotFailureKind::class],
                ['class' => NoteMaterialOutcome::class, 'method' => '__construct', 'visibility' => 'private', 'parameter' => 'material', 'position' => 1, 'type' => NoteMaterial::class],
                ['class' => NoteMaterialOutcome::class, 'method' => '__construct', 'visibility' => 'private', 'parameter' => 'base', 'position' => 2, 'type' => NoteBase::class],
                ['class' => NoteOutcome::class, 'method' => '__construct', 'visibility' => 'private', 'parameter' => 'material', 'position' => 2, 'type' => NoteMaterial::class],
                ['class' => NoteOutcome::class, 'method' => '__construct', 'visibility' => 'private', 'parameter' => 'base', 'position' => 3, 'type' => NoteBase::class],
                ['class' => NoteOutcome::class, 'method' => '__construct', 'visibility' => 'private', 'parameter' => 'failureKind', 'position' => 4, 'type' => OneShotFailureKind::class],
            ],
            self::containerCalledParametersWithNullClassDefaults(),
            'every constructor, handle(), __invoke() and controller action with a null-defaulting class parameter is one decided for the upgrade',
        );
    }

    #[Test]
    public function the_scan_covers_every_source_class(): void
    {
        $this->assertNotEmpty(self::sourceClassFiles(), 'fixture sanity: src/ has classes');
        $this->assertSame(
            array_values(self::sourceClassFiles()),
            self::sourceClasses(),
            'the inventory reflects over every class file under src/',
        );
    }

    #[Test]
    public function the_resolved_dispatcher_reads_its_analysis_model_from_the_container_each_time_it_decides(): void
    {
        $resolved = 0;
        $this->app->bind(AnalysisModel::class, function ($app) use (&$resolved): AnalysisModel {
            $resolved++;

            return new AnalysisModel($app->make(ModelCatalog::class));
        });

        $dispatcher = $this->app->make(AnalysisDispatcher::class);
        $this->assertInstanceOf(AnalysisDispatcher::class, $dispatcher);
        $this->assertSame(0, $resolved, 'resolving the dispatcher builds no analysis model: it holds none of its own');

        $now = Carbon::parse('2026-12-23 12:34:56', 'UTC');
        $this->assertSame(AnalysisDispatcher::NO_MODEL, $dispatcher->startRun(self::NODE_A, $now), 'fixture sanity: no model is chosen on this node');
        $this->assertSame(1, $resolved, 'its decision reads the analysis model from the container');

        $this->assertSame(AnalysisDispatcher::NO_MODEL, $dispatcher->startRun(self::NODE_A, $now));
        $this->assertSame(2, $resolved, 'and reads it afresh for every decision');
    }
}
