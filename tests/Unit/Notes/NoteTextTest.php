<?php

namespace Tests\Unit\Notes;

use ClarionApp\ProjectPortfolio\Describe\DescriptionText;
use ClarionApp\ProjectPortfolio\Notes\NoteText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A model's answer becomes a change note by the description's rules
 * (reasoning blocks removed, an unclosed one makes it unusable, one line
 * of plain text) with a 600-character cut. Nothing left means unusable.
 * DescriptionText::clean() takes the limit as a parameter; descriptions
 * keep their 1,000 characters.
 */
class NoteTextTest extends TestCase
{
    #[Test]
    public function reasoning_blocks_are_removed_and_the_text_is_one_line(): void
    {
        $this->assertSame(
            'Added a parser for numstat output. Fixed two tests.',
            NoteText::clean("<think>\nwhat changed?\n</think>\nAdded a parser for numstat output.\n\n  Fixed two tests.  ")
        );
        $this->assertSame('The final note.', NoteText::clean('leaked notes</reasoning>The final note.'));
    }

    #[Test]
    public function a_long_answer_of_4_byte_characters_is_cut_to_600_characters(): void
    {
        $answer = str_repeat("\u{1F600}", 3000);

        $note = NoteText::clean($answer);

        $this->assertIsString($note);
        $this->assertSame(600, mb_strlen($note, 'UTF-8'));
        $this->assertSame(str_repeat("\u{1F600}", 600), $note);
    }

    #[Test]
    public function it_is_the_description_rule_with_a_600_character_limit(): void
    {
        $answer = '<thinking>x</thinking>'.str_repeat('Long sentence here.', 100)."\x07 <b>kept</b>";

        $this->assertSame(DescriptionText::clean($answer, 600), NoteText::clean($answer));
        $this->assertSame(600, mb_strlen((string) DescriptionText::clean($answer, 600), 'UTF-8'), 'the limit is applied');
        $this->assertSame(1000, mb_strlen((string) DescriptionText::clean(str_repeat('words ', 400)), 'UTF-8'), 'descriptions keep 1,000 characters');
    }

    /** @return array<string, array{0: string}> */
    public static function unusable(): array
    {
        return [
            'empty'                      => [''],
            'whitespace only'            => [" \n\t "],
            'control characters only'    => ["\x01\x02\x7f"],
            'a reasoning block only'     => ['<think>only private notes</think>'],
            'an unclosed reasoning block' => ['Partial answer <think>and then nothing'],
        ];
    }

    #[DataProvider('unusable')]
    #[Test]
    public function nothing_left_is_unusable(string $answer): void
    {
        $this->assertNull(NoteText::clean($answer));
    }
}
