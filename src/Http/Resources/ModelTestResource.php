<?php

namespace ClarionApp\ProjectPortfolio\Http\Resources;

use Carbon\CarbonInterface;
use ClarionApp\ProjectPortfolio\Analysis\ModelCatalog;
use ClarionApp\ProjectPortfolio\Models\ModelTest;

/**
 * The test object. `abandoned` is derived here from
 * the row's bounds (queued past `queued_pending_seconds`, running past the
 * attempt lease) and never stored.
 */
final class ModelTestResource
{
    public const TESTING = 'Testing…';

    public const SUCCEEDED = 'The model answered. This choice works.';

    public const ABANDONED = 'The test did not finish. Try again.';

    /** @return array<string, mixed> exactly the API's keys */
    public static function for(ModelTest $test, CarbonInterface $now): array
    {
        $state = $test->shownState($now);

        return [
            'id'          => (string) $test->id,
            'server_id'   => (string) $test->server_id,
            'server_name' => app(ModelCatalog::class)->serverName((string) $test->server_id),
            'model'       => (string) $test->model,
            'state'       => $state,
            'message'     => match ($state) {
                ModelTest::QUEUED, ModelTest::RUNNING => self::TESTING,
                ModelTest::SUCCEEDED                  => self::SUCCEEDED,
                ModelTest::ABANDONED                  => self::ABANDONED,
                default                               => (string) $test->reason,
            },
            'queued_at'   => $test->queued_at?->toIso8601String(),
            'started_at'  => $test->started_at?->toIso8601String(),
            'finished_at' => $test->finished_at?->toIso8601String(),
        ];
    }
}
