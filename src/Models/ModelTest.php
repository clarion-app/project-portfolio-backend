<?php

namespace ClarionApp\ProjectPortfolio\Models;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use ClarionApp\ProjectPortfolio\Models\Concerns\HasOrderedUuids;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Database\Eloquent\Model;

/**
 * A user's test of a server and model on this node: one row per node and
 * user. Never bridged.
 *
 * The model is kept as requested (control characters removed, cut to 255
 * characters); the failure sentence is cut to one line of 255 characters.
 */
class ModelTest extends Model
{
    use HasOrderedUuids;

    protected $table = 'project_portfolio_model_tests';

    protected $guarded = [];

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Derived when shown, never stored. */
    public const ABANDONED = 'abandoned';

    /** @var array<string, array{0: 'line'|'cut', 1: int}> */
    private const TEXT_CUTS = [
        'model'  => ['cut', 255],
        'reason' => ['line', 255],
    ];

    protected function casts(): array
    {
        return [
            'queued_at'   => 'datetime',
            'started_at'  => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Still in progress at $now: queued and not yet past the queued bound
     * (`queued_pending_seconds`), or running and not yet past the attempt
     * lease. A row past its bound is abandoned, and a new test is allowed.
     */
    public function inProgress(CarbonInterface $now): bool
    {
        $state = (string) $this->getAttribute('state');
        $queuedAt = $this->getAttribute('queued_at');
        $startedAt = $this->getAttribute('started_at');

        if ($state === self::QUEUED) {
            return $queuedAt !== null
                && $queuedAt->greaterThan($now->copy()->subSeconds((int) config('project-portfolio.queued_pending_seconds', 900)));
        }

        if ($state === self::RUNNING) {
            return $startedAt !== null
                && $startedAt->greaterThan($now->copy()->subSeconds(RequestBound::leaseSeconds()));
        }

        return false;
    }

    /** The state as shown: `abandoned` is a queued or running row past its bound. */
    public function shownState(CarbonInterface $now): string
    {
        $state = (string) $this->getAttribute('state');

        if (($state === self::QUEUED || $state === self::RUNNING) && ! $this->inProgress($now)) {
            return self::ABANDONED;
        }

        return $state;
    }

    public function setAttribute($key, $value)
    {
        if (isset(self::TEXT_CUTS[$key]) && is_string($value)) {
            [$mode, $limit] = self::TEXT_CUTS[$key];
            $value = TextCut::{$mode}($value, $limit);
        }

        return parent::setAttribute($key, $value);
    }
}
