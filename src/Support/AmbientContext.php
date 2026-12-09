<?php

namespace ClarionApp\ProjectPortfolio\Support;

use Illuminate\Support\Facades\Context;

/**
 * The assistant's ambient run and budget ids, which a queued job may have
 * carried over from whatever dispatched it. A job hides
 * them at its start and puts back exactly what it found in a `finally`,
 * so neither a run id nor a budget reaches its model request or leaks
 * into the next job on the worker.
 */
final class AmbientContext
{
    private const KEYS = ['run_id', 'task_budget_id'];

    /** @return array<string, mixed> what was there, to hand to restore() */
    public static function hide(): array
    {
        $saved = [];

        foreach (self::KEYS as $key) {
            if (Context::has($key)) {
                $saved[$key] = Context::get($key);
            }
            Context::forget($key);
        }

        return $saved;
    }

    /** @param array<string, mixed> $saved the value hide() returned */
    public static function restore(array $saved): void
    {
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $saved)) {
                Context::add($key, $saved[$key]);
            } else {
                Context::forget($key);
            }
        }
    }
}
