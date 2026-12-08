<?php

namespace Tests\Unit\Support;

use ClarionApp\ProjectPortfolio\Support\TextCut;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DM (A2): cut() always removes control characters (C0, DEL, C1) and cuts
 * multibyte-safely; line() additionally collapses every run of whitespace
 * to one space and trims. null stays null in both modes.
 */
class TextCutTest extends TestCase
{
    #[Test]
    public function cut_strips_c0_del_and_c1_control_characters(): void
    {
        $this->assertSame('abcd', TextCut::cut("a\x00b\x7fc\x80d", 255));
        $this->assertSame('ab', TextCut::cut("a\x1fb\x9f", 255));
    }

    #[Test]
    public function cut_keeps_whitespace_runs_and_does_not_trim(): void
    {
        $this->assertSame("  a  b  ", TextCut::cut("  a  b  ", 255));
    }

    #[Test]
    public function cut_is_multibyte_safe_at_120_255_and_500(): void
    {
        // é in UTF-8, two bytes per character.
        $char = "\xC3\xA9";

        foreach ([120, 255, 500] as $limit) {
            $value = str_repeat($char, $limit + 10);

            $cut = TextCut::cut($value, $limit);

            $this->assertSame($limit, mb_strlen($cut, 'UTF-8'), "cut to $limit characters");
            $this->assertSame($limit * 2, strlen($cut), 'no split multibyte character');
            $this->assertSame(mb_substr($value, 0, $limit, 'UTF-8'), $cut);
        }
    }

    #[Test]
    public function cut_backs_up_to_a_character_boundary(): void
    {
        $value = 'a'.str_repeat("\xC3\xA9", 120); // 1 + 120 characters

        $this->assertSame(120, mb_strlen(TextCut::cut($value, 120), 'UTF-8'));
        $this->assertSame('a'.str_repeat("\xC3\xA9", 119), TextCut::cut($value, 120));
    }

    #[Test]
    public function line_strips_control_characters_too(): void
    {
        $this->assertSame('a b', TextCut::line("a\x00\x7f b\x85", 255));
    }

    #[Test]
    public function line_collapses_whitespace_runs_and_trims(): void
    {
        $this->assertSame('a b c', TextCut::line("  a \t\n  b   c  ", 255));
    }

    #[Test]
    public function cut_and_line_of_null_stay_null(): void
    {
        $this->assertNull(TextCut::cut(null, 120));
        $this->assertNull(TextCut::line(null, 120));
    }
}
