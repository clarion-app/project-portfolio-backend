<?php

namespace Tests\Unit\Describe;

use ClarionApp\ProjectPortfolio\Describe\TokenEstimate;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The stated estimate: one token per two UTF-8 bytes, rounded up, for
 * ASCII and multibyte text alike.
 */
class TokenEstimateTest extends TestCase
{
    #[Test]
    public function it_is_the_utf8_byte_count_halved_and_rounded_up(): void
    {
        $cases = [
            'one ASCII byte'          => ['a', 1],
            'two ASCII bytes'         => ['ab', 1],
            'three ASCII bytes'       => ['abc', 2],
            '32,000 ASCII bytes'      => [str_repeat('x', 32000), 16000],
            '32,001 ASCII bytes'      => [str_repeat('x', 32001), 16001],
            'empty'                   => ['', 0],
            'a 2-byte character'      => ['é', 1],
            'a 3-byte character'      => ['日', 2],
            'two 3-byte characters'   => ['日本', 3],
            'a 4-byte character'      => ["\u{1F600}", 2],
            'mixed, 1 + 2 + 3 + 4 bytes' => ["a\u{E9}\u{65E5}\u{1F600}", 5],
        ];

        foreach ($cases as $label => [$text, $tokens]) {
            $this->assertSame($tokens, TokenEstimate::of($text), $label.' ('.strlen($text).' bytes)');
        }
    }
}
