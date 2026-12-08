<?php

namespace ClarionApp\ProjectPortfolio;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\ProjectPortfolio\Assistant\AssistantOffering;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Scheduling\Schedule;
use RuntimeException;

class ProjectPortfolioServiceProvider extends ClarionPackageServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/project-portfolio.php', 'project-portfolio');
    }

    public function boot(): void
    {
        parent::boot();

        $this->guardConfig();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->app->afterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->scheduleSweep($schedule);
        });

        $this->offerToAssistant();

        if (! $this->app->routesAreCached()) {
            require __DIR__.'/../routes/api.php';
        }
    }

    /**
     * The scheduled portfolio sweep. Empty for now; the sweep is wired up in
     * a later task. Registered through afterResolving so the callback only
     * runs once the scheduler is resolved: no query, nothing queued at boot.
     */
    private function scheduleSweep(Schedule $schedule): void
    {
        // The scheduled portfolio sweep is wired up in a later task.
    }

    /**
     * R8: guard pure configuration, throwing a RuntimeException that names
     * the offending key. Reads config only — no query.
     */
    private function guardConfig(): void
    {
        $scanInterval = (int) config('project-portfolio.scan_interval_minutes', 15);
        $runSeconds = (int) config('project-portfolio.run_seconds', 45);
        $checkSeconds = (int) config('project-portfolio.check_seconds', 20);
        $gitTimeout = (int) config('project-portfolio.git_timeout_seconds', 10);
        $claimSeconds = (int) config('project-portfolio.claim_seconds', 60);
        $mutexMinutes = (int) config('project-portfolio.scan_mutex_minutes', 2);

        if ($scanInterval < 1) {
            throw new RuntimeException(
                "project-portfolio.scan_interval_minutes must be at least 1 (got {$scanInterval})"
            );
        }

        if ($runSeconds + $checkSeconds >= $mutexMinutes * 60) {
            throw new RuntimeException(
                "project-portfolio.run_seconds + check_seconds ({$runSeconds} + {$checkSeconds}) must be less than scan_mutex_minutes * 60 ({$mutexMinutes} * 60)"
            );
        }

        if ($claimSeconds <= $checkSeconds) {
            throw new RuntimeException(
                "project-portfolio.claim_seconds must be greater than check_seconds ({$claimSeconds} <= {$checkSeconds})"
            );
        }

        if ($gitTimeout > $checkSeconds) {
            throw new RuntimeException(
                "project-portfolio.git_timeout_seconds must be at most check_seconds ({$gitTimeout} > {$checkSeconds})"
            );
        }
    }

    /**
     * R8: append the two package patterns to the llm-client api denylist,
     * keeping the existing entries; register the offering transformer when
     * Scramble is present.
     */
    private function offerToAssistant(): void
    {
        if (class_exists(Scramble::class)) {
            $config = Scramble::configure();
            $registered = false;

            foreach ($config->documentTransformers->all() as $transformer) {
                if ($transformer instanceof AssistantOffering) {
                    $registered = true;
                    break;
                }
            }

            if (! $registered) {
                $config->withDocumentTransformers(new AssistantOffering());
            }
        }

        config([
            'llm-client.api_denylist' => array_values(array_unique(array_merge(
                config('llm-client.api_denylist', []),
                [
                    '/clarion-app/project-portfolio*',
                    '/api/clarion-app/project-portfolio*',
                ],
            ))),
        ]);
    }
}
