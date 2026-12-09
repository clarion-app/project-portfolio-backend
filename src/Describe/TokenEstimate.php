<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * The stated token estimate for a request: one token per two UTF-8 bytes,
 * rounded up. It over-estimates English and code, and can under-estimate
 * text dense in CJK characters or emoji. Pure.
 */
final class TokenEstimate
{
    public static function of(string $text): int
    {
        return intdiv(strlen($text) + 1, 2);
    }
}
