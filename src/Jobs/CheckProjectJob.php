<?php

namespace ClarionApp\ProjectPortfolio\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued by an add (and, later, a move, a check-now and a resume) to run one
 * check of the project on this node. Stub for now: the add queues it, but the
 * check itself is filled in a later task. `tries = 1` (R8).
 */
class CheckProjectJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A check is not retried; the next scheduled sweep re-checks. */
    public int $tries = 1;

    public function __construct(
        public string $projectId,
    ) {
    }

    public function handle(): void
    {
        // The check itself lands in a later task; the stub does nothing.
    }
}
