<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModel;
use ClarionApp\ProjectPortfolio\Analysis\AnalysisModelState;
use ClarionApp\ProjectPortfolio\Analysis\ModelCatalog;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Settings\EffectiveSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Http\Request;

/**
 * What every project's pending reason in one HTTP request is decided
 * against: this node's setting state, the limits in effect (the request's
 * one settings snapshot), the lane's
 * back-off and the daily count. Built once per request (kept on the
 * request itself, so a later request never sees an earlier one's state)
 * and read-only. The lane and the daily count are read only when a
 * reason needs them.
 */
final class DescriptionContext
{
    private const ATTRIBUTE = 'project-portfolio.description-context';

    private bool $laneRead = false;

    private ?CarbonInterface $backoffUntil = null;

    private ?int $dailyCount = null;

    private function __construct(
        public readonly ?string $nodeId,
        public readonly AnalysisModelState $setting,
        public readonly CarbonInterface $now,
        private readonly EffectiveSettings $settings,
    ) {}

    /** This request's context, built on first use. */
    public static function for(Request $request): self
    {
        $context = $request->attributes->get(self::ATTRIBUTE);
        if ($context instanceof self) {
            return $context;
        }

        $context = self::build(NodeSettings::forRequest($request));
        $request->attributes->set(self::ATTRIBUTE, $context);

        return $context;
    }

    /** A context outside a request reads the settings in effect now, unless given a snapshot. */
    public static function build(?EffectiveSettings $settings = null): self
    {
        $nodeId = NodeIdentity::current();

        if (! app(ModelCatalog::class)->available()) {
            $setting = AnalysisModelState::unavailable();
        } elseif ($nodeId === null) {
            $setting = AnalysisModelState::unset();
        } else {
            $setting = app(AnalysisModel::class)->current($nodeId);
        }

        return new self($nodeId, $setting, now(), $settings ?? NodeSettings::current());
    }

    /** `meta.analysis_model`: set, unset, server_gone or unavailable. */
    public function analysisModelMeta(): string
    {
        return match ($this->setting->kind) {
            AnalysisModelState::READY       => 'set',
            AnalysisModelState::SERVER_GONE => 'server_gone',
            AnalysisModelState::UNAVAILABLE => 'unavailable',
            default                         => 'unset',
        };
    }

    public function limitsZero(): bool
    {
        return $this->settings->requestsPerRun === 0 || $this->settings->requestsPerDay === 0;
    }

    public function backingOff(): bool
    {
        if (! $this->laneRead) {
            $this->laneRead = true;
            $this->backoffUntil = $this->nodeId === null
                ? null
                : DescribeLane::query()->where('node_id', $this->nodeId)->first()?->backoff_until;
        }

        return $this->backoffUntil !== null && $this->backoffUntil->greaterThan($this->now);
    }

    public function dailyLimitReached(): bool
    {
        if ($this->nodeId === null) {
            return false;
        }

        $this->dailyCount ??= DescriptionRequest::countedInLastDay($this->nodeId, $this->now);

        return $this->dailyCount >= $this->settings->requestsPerDay;
    }
}
