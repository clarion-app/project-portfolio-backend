<?php

namespace Tests\Support;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Tests\Feature\Describe\Concerns\DescribeJourney;

/**
 * The change-note journeys, driven the way production drives them, on top
 * of the description run's helpers (DescribeJourney: the stand-ins, the
 * setting over HTTP, the describe sweep, the queue, scanAt, the reads over
 * HTTP, duringTheRequest, the lane).
 *
 * A class using this trait also uses `Tests\Feature\Scan\Concerns\ScanChecks`
 * (as DescribeJourney requires) and calls stopStandIns() and the builder's
 * cleanup() in its tearDown.
 */
trait NoteJourney
{
    use DescribeJourney;

    /**
     * Allow $builder's run root, add $dir through POST /projects as $owner
     * (or a fresh user) and run its queued first check. Returns the project id.
     */
    protected function addRepo(GitRepoBuilder $builder, string $dir, ?User $owner = null): string
    {
        $this->allowRoots($builder->root());

        return $this->addAndCheck($dir, $owner);
    }

    /**
     * $minutes simulated minutes from the current clock: each one moves the
     * clock a minute on, runs a scan sweep, then a describe sweep and the
     * queue until empty. Returns each minute's describe outcome, in order.
     *
     * @return list<string>
     */
    protected function everyMinuteFor(int $minutes): array
    {
        $outcomes = [];
        for ($i = 0; $i < $minutes; $i++) {
            Carbon::setTestNow(Carbon::now('UTC')->addMinute());
            $this->runScan();
            $outcomes[] = $this->describeAndWork();
        }

        return $outcomes;
    }
}
