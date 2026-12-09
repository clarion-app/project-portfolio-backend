<?php

namespace Tests\Unit\Support;

use ClarionApp\ProjectPortfolio\Support\TextCut;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every well-formed UTF-8 character survives a cut, including the ranges
 * whose lead byte is E0 (U+0800..U+0FFF) or F0 (U+10000..U+3FFFF, where
 * most emoji live); the overlong forms of those lead bytes, which are not
 * UTF-8, are dropped.
 */
class TextCutCharacterRangeTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function wellFormed(): array
    {
        return [
            'U+0800 (first three-byte)'      => ["\u{0800}"],
            'U+0904 Devanagari'              => ["\u{0904}"],
            'U+0FFF'                         => ["\u{0FFF}"],
            'U+1000 Myanmar'                 => ["\u{1000}"],
            'U+10000 (first four-byte)'      => ["\u{10000}"],
            'U+1F600 emoji'                  => ["\u{1F600}"],
            'U+3FFFF'                        => ["\u{3FFFF}"],
            'U+40000'                        => ["\u{40000}"],
            'U+10FFFF (last)'                => ["\u{10FFFF}"],
        ];
    }

    #[DataProvider('wellFormed')]
    #[Test]
    public function a_well_formed_character_is_kept(string $character): void
    {
        $this->assertSame('a'.$character.'b', TextCut::cut('a'.$character.'b', 10));
        $this->assertSame('a'.$character.'b', TextCut::line('a'.$character.'b', 10));
    }

    #[Test]
    public function a_long_run_of_emoji_is_cut_to_the_limit(): void
    {
        $cut = TextCut::line(str_repeat("\u{1F600}", 3000), 1000);

        $this->assertSame(str_repeat("\u{1F600}", 1000), $cut);
    }

    /** @return array<string, array{0: string}> */
    public static function overlong(): array
    {
        return [
            'E0 80 80 (overlong NUL)'    => ["\xE0\x80\x80"],
            'E0 9F BF (overlong U+07FF)' => ["\xE0\x9F\xBF"],
            'F0 80 80 80 (overlong NUL)' => ["\xF0\x80\x80\x80"],
            'F0 8F BF BF (overlong)'     => ["\xF0\x8F\xBF\xBF"],
        ];
    }

    #[DataProvider('overlong')]
    #[Test]
    public function an_overlong_form_is_dropped(string $bytes): void
    {
        $this->assertSame('ab', TextCut::cut('a'.$bytes.'b', 10));
    }
}
