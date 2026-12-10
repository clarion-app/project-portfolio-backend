<?php

namespace ClarionApp\ProjectPortfolio;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisDispatcher;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisSettings;
use ClarionApp\ProjectPortfolio\Analysis\ModelCatalog;
use ClarionApp\ProjectPortfolio\Analysis\ModelGateway;
use ClarionApp\ProjectPortfolio\Assistant\AssistantOffering;
use ClarionApp\ProjectPortfolio\Console\DescribeProjectsCommand;
use ClarionApp\ProjectPortfolio\Console\PullProjectsCommand;
use ClarionApp\ProjectPortfolio\Console\ScanProjectsCommand;
use ClarionApp\ProjectPortfolio\Scan\MonotonicRunClock;
use ClarionApp\ProjectPortfolio\Scan\RunClock;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Scheduling\Schedule;
use RuntimeException;

class ProjectPortfolioServiceProvider extends ClarionPackageServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/project-portfolio.php', 'project-portfolio');

        // The run's clock. One instance per resolution, so each run of
        // the sweep starts its elapsed time at zero. A test may bind a
        // stepping clock over this.
        $this->app->bind(RunClock::class, static fn (): MonotonicRunClock => new MonotonicRunClock());

        // The read-only list of model servers and models, and the one way
        // to a model.
        $this->app->bind(ModelCatalog::class, static fn (): ModelCatalog => new ModelCatalog());
        $this->app->bind(ModelGateway::class, static fn (): ModelGateway => new ModelGateway());

        // The setting's one writer, and the one place that queues model work.
        $this->app->bind(AnalysisSettings::class, static fn ($app): AnalysisSettings => new AnalysisSettings($app->make(ModelCatalog::class)));
        $this->app->bind(AnalysisDispatcher::class, static fn (): AnalysisDispatcher => new AnalysisDispatcher());
    }

    public function boot(): void
    {
        parent::boot();

        $this->commands([ScanProjectsCommand::class, DescribeProjectsCommand::class, PullProjectsCommand::class]);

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
     * The scheduled portfolio sweep: one
     * `project-portfolio:scan` event every minute, `withoutOverlapping`
     * with the configured mutex window (never the 24-hour default),
     * in the background (a 45-second run must not delay the node's other
     * scheduled tasks). Next to it, one `project-portfolio:describe` event
     * every minute with its own mutex window, and one
     * `project-portfolio:pull` event every minute with its own. Registered through
     * afterResolving so the callback only runs once the scheduler is
     * resolved: no query at boot.
     */
    private function scheduleSweep(Schedule $schedule): void
    {
        $schedule->command(ScanProjectsCommand::class)
            ->everyMinute()
            ->withoutOverlapping((int) config('project-portfolio.scan_mutex_minutes', 2))
            ->runInBackground();

        // The describe sweep: it only decides and queues, in one short
        // transaction, so it needs no background process. Its own mutex,
        // so it never waits on the scan nor the scan on it.
        $schedule->command(DescribeProjectsCommand::class)
            ->everyMinute()
            ->withoutOverlapping((int) config('project-portfolio.describe_mutex_minutes', 2));

        // The pull sweep: it only decides and queues, in short single-row
        // statements (pulls run in the queue worker), so it needs no
        // background process. Its own mutex.
        $schedule->command(PullProjectsCommand::class)
            ->everyMinute()
            ->withoutOverlapping((int) config('project-portfolio.pull_mutex_minutes', 2));
    }

    /**
     * Guard pure configuration, throwing a RuntimeException that names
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

        foreach (['describe_per_run_limit', 'describe_daily_limit'] as $key) {
            if (self::wholeNumber(config("project-portfolio.{$key}")) === null) {
                throw new RuntimeException("project-portfolio.{$key} must be an integer of at least 0");
            }
        }

        $minimums = ['readme_max_bytes' => 1024, 'queued_pending_seconds' => 60];
        foreach ($minimums as $key => $minimum) {
            $value = self::wholeNumber(config("project-portfolio.{$key}"));
            if ($value === null || $value < $minimum) {
                throw new RuntimeException("project-portfolio.{$key} must be an integer of at least {$minimum}");
            }
        }

        $this->guardPullConfig();
    }

    /**
     * The pull settings: whole numbers with their minimums, then the time
     * limits that must fit inside each other (the fetch and the update
     * inside the pull limit; the pull lease outliving the job's own timeout
     * of pull_seconds + 30 by at least 10 seconds).
     */
    private function guardPullConfig(): void
    {
        $minimums = [
            'pull_interval_minutes'       => 1,
            'pull_fetch_seconds'          => 1,
            'pull_update_seconds'         => 1,
            'pull_seconds'                => 1,
            'pull_consistency_seconds'    => 1,
            'pull_claim_seconds'          => 1,
            'pull_queued_pending_seconds' => 60,
            'pull_per_run'                => 1,
            'pull_in_flight'              => 1,
            'pull_mutex_minutes'          => 1,
            'pull_backoff_cap_minutes'    => 1,
        ];

        $values = [];
        foreach ($minimums as $key => $minimum) {
            $value = self::wholeNumber(config("project-portfolio.{$key}"));
            if ($value === null || $value < $minimum) {
                throw new RuntimeException("project-portfolio.{$key} must be an integer of at least {$minimum}");
            }
            $values[$key] = $value;
        }

        $fetch = $values['pull_fetch_seconds'];
        $update = $values['pull_update_seconds'];
        $pull = $values['pull_seconds'];
        $claim = $values['pull_claim_seconds'];

        if ($fetch + $update > $pull) {
            throw new RuntimeException(
                "project-portfolio.pull_fetch_seconds + pull_update_seconds ({$fetch} + {$update}) must be at most pull_seconds ({$pull})"
            );
        }

        if ($pull + 30 + 10 > $claim) {
            throw new RuntimeException(
                "project-portfolio.pull_seconds + 30 + 10 ({$pull} + 40) must be at most pull_claim_seconds ({$claim})"
            );
        }
    }

    /**
     * A whole number of at least 0, given as an integer or as its text (an
     * environment value arrives as text); null for anything else.
     */
    private static function wholeNumber(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT);

        return $number === false || $number < 0 ? null : $number;
    }

    /**
     * Register the offering transformer when Scramble is present, and append
     * AssistantOffering::DENYLIST_PATTERNS to the llm-client api denylist,
     * keeping the existing entries and adding each pattern once (booting
     * again, as under config:cache, adds nothing). The patterns name only
     * the operations the assistant must never reach, so the four offered
     * ones pass the validator; the route-side refusal covers the rest.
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
                AssistantOffering::DENYLIST_PATTERNS,
            ))),
        ]);
    }
}
