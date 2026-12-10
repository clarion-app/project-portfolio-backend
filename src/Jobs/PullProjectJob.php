<?php

namespace ClarionApp\ProjectPortfolio\Jobs;

use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One pull of one project on this node.
 *
 * Placeholder: it does nothing yet.
 */
class PullProjectJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** The worker's own kill: pull_seconds + 30, above the worst case of one pull. */
    public $timeout;

    public function __construct(
        public string $nodeId,
        public string $projectId,
        public string $token,
    ) {
        $this->timeout = PullSettings::jobTimeout();
    }

    public function handle(): void
    {
    }
}
