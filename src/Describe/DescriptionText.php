<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\ProjectPortfolio\Support\TextCut;

/**
 * Cleans a model's answer into stored text (a description, or a change
 * note with its own limit):
 *
 * 1. `<think>`, `<thinking>` and `<reasoning>` blocks are removed, case
 *    insensitively and across lines;
 * 2. if a closing tag of one of them is left without its opening tag, only
 *    the text after the last such tag is kept;
 * 3. if an opening tag is left unclosed, the answer is unusable;
 * 4. whitespace is collapsed to single spaces, control characters are
 *    removed, and the text is trimmed and cut to the limit (1,000
 *    characters unless given) on a character boundary;
 * 5. nothing left means unusable.
 *
 * Markup and links are not stripped: they are kept as text and shown as
 * text. Pure: no I/O.
 */
final class DescriptionText
{
    /** The stored description's length limit, in characters. */
    public const MAX_CHARACTERS = 1000;

    /** The sentence for an answer that leaves nothing after cleaning. */
    public const NO_USABLE_TEXT = 'The model\'s answer had no usable text.';

    /** A whole reasoning block; the closing tag names the same kind. */
    private const BLOCK = '#<(think|thinking|reasoning)>.*?</\1>#is';

    /** A closing reasoning tag, together with everything before it. */
    private const UP_TO_LAST_CLOSING = '#^.*</(?:think|thinking|reasoning)>#is';

    private const OPENING = '#<(?:think|thinking|reasoning)>#i';

    /** @return string|null the cleaned text, or null when the answer is unusable */
    public static function clean(string $answer, int $limit = self::MAX_CHARACTERS): ?string
    {
        $text = preg_replace(self::BLOCK, ' ', $answer);
        if (! is_string($text)) {
            return null;
        }

        // Greedy: everything up to and including the last closing tag.
        $text = preg_replace(self::UP_TO_LAST_CLOSING, '', $text);
        if (! is_string($text)) {
            return null;
        }

        if (preg_match(self::OPENING, $text) !== 0) {
            return null;
        }

        // Line breaks and tabs become spaces before the control characters
        // are removed, so words on separate lines stay separate.
        $text = preg_replace('/[\t\n\v\f\r ]+/', ' ', $text);
        if (! is_string($text)) {
            return null;
        }

        $text = rtrim((string) TextCut::line($text, $limit));

        return $text === '' ? null : $text;
    }
}
