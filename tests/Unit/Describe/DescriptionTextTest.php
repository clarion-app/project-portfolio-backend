<?php

namespace Tests\Unit\Describe;

use ClarionApp\ProjectPortfolio\Describe\DescriptionText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A model's answer becomes the stored description: reasoning blocks are
 * removed, an answer that leaves one open is unusable, the rest is one line
 * of plain text cut to 1,000 characters. Markup and links are kept as text.
 */
class DescriptionTextTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function reasoningBlocks(): array
    {
        return [
            'think'                       => ['<think>private notes</think>The final answer.', 'The final answer.'],
            'thinking'                    => ['<thinking>private notes</thinking>The final answer.', 'The final answer.'],
            'reasoning'                   => ['<reasoning>private notes</reasoning>The final answer.', 'The final answer.'],
            'upper case'                  => ['<THINK>private notes</THINK>The final answer.', 'The final answer.'],
            'mixed case tags'             => ['<Thinking>private notes</thINKing>The final answer.', 'The final answer.'],
            'across lines'                => ["<think>\nline one\nline two\n</think>\nThe final answer.", 'The final answer.'],
            'block in the middle'         => ['Before <reasoning>private</reasoning> after.', 'Before after.'],
            'several blocks of each kind' => ['<think>a</think>One <thinking>b</thinking>two <reasoning>c</reasoning>three.', 'One two three.'],
        ];
    }

    #[DataProvider('reasoningBlocks')]
    #[Test]
    public function reasoning_blocks_are_removed(string $answer, string $expected): void
    {
        $this->assertSame($expected, DescriptionText::clean($answer));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function loneClosingTags(): array
    {
        return [
            'think'          => ['leaked notes</think>The final answer.', 'The final answer.'],
            'thinking'       => ['leaked notes</thinking>The final answer.', 'The final answer.'],
            'reasoning'      => ['leaked notes</REASONING>The final answer.', 'The final answer.'],
            'the last one'   => ['first</think>second</reasoning>The final answer.', 'The final answer.'],
            'after a block'  => ['<think>a</think>leaked</think> The final answer.', 'The final answer.'],
        ];
    }

    #[DataProvider('loneClosingTags')]
    #[Test]
    public function only_the_text_after_a_lone_closing_tag_is_kept(string $answer, string $expected): void
    {
        $this->assertSame($expected, DescriptionText::clean($answer));
    }

    /** @return array<string, array{0: string}> */
    public static function unclosedOpeningTags(): array
    {
        return [
            'think'             => ['A start. <think>never closed'],
            'thinking'          => ['<thinking>never closed, and more text'],
            'reasoning'         => ["Text\n<REASONING>\nnever closed"],
            'after a block'     => ['<think>closed</think>The answer <think>then open again'],
        ];
    }

    #[DataProvider('unclosedOpeningTags')]
    #[Test]
    public function an_unclosed_opening_tag_makes_the_answer_unusable(string $answer): void
    {
        $this->assertNull(DescriptionText::clean($answer));
    }

    #[Test]
    public function whitespace_is_collapsed_to_single_spaces_and_trimmed(): void
    {
        $this->assertSame(
            'Line one line two line three.',
            DescriptionText::clean("  Line one\n\n  line\ttwo\r\nline   three.  \n")
        );
    }

    #[Test]
    public function control_characters_are_removed(): void
    {
        $this->assertSame('A tidy answer.', DescriptionText::clean("A ti\x07dy\x00 ans\x1Bwer.\x7F"));
    }

    /** @return array<string, array{0: string}> */
    public static function longAnswers(): array
    {
        return [
            'two-byte characters'  => [str_repeat('é', 3000)],
            'four-byte characters' => [str_repeat('😀', 3000)],
            'ascii words'          => [str_repeat('word ', 600)],
        ];
    }

    #[DataProvider('longAnswers')]
    #[Test]
    public function a_long_answer_is_cut_to_1000_characters_on_a_character_boundary(string $answer): void
    {
        $clean = DescriptionText::clean($answer);

        $this->assertIsString($clean);
        $this->assertLessThanOrEqual(1000, mb_strlen($clean, 'UTF-8'), 'at most 1,000 characters');
        $this->assertGreaterThanOrEqual(999, mb_strlen($clean, 'UTF-8'), 'cut at the limit, not shorter');
        $this->assertTrue(mb_check_encoding($clean, 'UTF-8'), 'no character is split');
        $this->assertStringStartsWith(mb_substr(trim($answer), 0, 10, 'UTF-8'), $clean, 'the leading part is kept');
    }

    /** @return array<string, array{0: string}> */
    public static function emptyAnswers(): array
    {
        return [
            'empty'                  => [''],
            'whitespace'             => [" \n\t "],
            'control characters'     => ["\x00\x07"],
            'only a reasoning block' => ['<think>all of it is reasoning</think>'],
            'block and whitespace'   => ["<thinking>notes</thinking>\n  \n"],
        ];
    }

    #[DataProvider('emptyAnswers')]
    #[Test]
    public function an_answer_with_nothing_left_is_unusable(string $answer): void
    {
        $this->assertNull(DescriptionText::clean($answer));
    }

    /** @return array<string, array{0: string}> */
    public static function markup(): array
    {
        return [
            'script and javascript link' => ['<script>alert(1)</script> [x](javascript:alert(1))'],
            'html and a url'             => ['<b>Bold</b> project, see https://example.test/page?a=1&b=2'],
            'markdown'                   => ['# Heading **strong** `code`'],
        ];
    }

    #[DataProvider('markup')]
    #[Test]
    public function markup_and_links_are_kept_as_text(string $answer): void
    {
        $this->assertSame($answer, DescriptionText::clean($answer));
    }
}
