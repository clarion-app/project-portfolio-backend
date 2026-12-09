<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * The longest one description request may take, and the attempt lease.
 *
 * A request can take as long as the slowest configured model provider's
 * time limit (never counted below 240 s), plus the time to read the
 * material (check_seconds), plus a 40 s margin. The attempt lease is that
 * bound plus 30 s.
 */
final class RequestBound
{
    private const PROVIDER_FLOOR_SECONDS = 240;

    private const MARGIN_SECONDS = 40;

    private const LEASE_EXTRA_SECONDS = 30;

    public static function seconds(): int
    {
        return self::providerTimeout()
            + (int) config('project-portfolio.check_seconds', 20)
            + self::MARGIN_SECONDS;
    }

    public static function leaseSeconds(): int
    {
        return self::seconds() + self::LEASE_EXTRA_SECONDS;
    }

    /**
     * The slowest of the openai, anthropic and llama.cpp time limits, read
     * under the same keys llm-client's own tool lease reads them.
     *
     * llm-client sends llama.cpp requests with a fixed 240 s limit (its
     * one-shot path sets no per-request limit, and its `llama.cpp` config
     * entry is not read for one), and `llama_cpp.timeout` is read by
     * nothing but that tool lease and this bound. Today it adds nothing beyond the 240 s floor; a host
     * that sets it only makes the bound longer, never shorter.
     */
    private static function providerTimeout(): int
    {
        return max(
            (int) config('llm-client.providers.openai.timeout', self::PROVIDER_FLOOR_SECONDS),
            (int) config('llm-client.providers.anthropic.timeout', self::PROVIDER_FLOOR_SECONDS),
            (int) config('llm-client.providers.llama_cpp.timeout', self::PROVIDER_FLOOR_SECONDS),
            self::PROVIDER_FLOOR_SECONDS,
        );
    }
}
