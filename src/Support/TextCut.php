<?php

namespace ClarionApp\ProjectPortfolio\Support;

/**
 * DM (A2): cut() always removes control characters (C0, DEL, C1) and cuts
 * multibyte-safely; line() additionally collapses every run of whitespace
 * to one space and trims. null stays null in both modes.
 *
 * Control characters are removed without ever splitting a multibyte
 * character: C0 and DEL are single bytes that can never be part of a
 * UTF-8 sequence; C1 codepoints are the two-byte sequences
 * \xC2\x80 .. \xC2\x9F; and any remaining stray byte (including a stray
 * 0x80 .. 0x9F) is dropped by keeping only well-formed UTF-8 sequences.
 */
final class TextCut
{
    /** A well-formed UTF-8 sequence (byte-level, so it runs on any input). */
    private const UTF8_SEQUENCE = '/(?:'
        .'[\x00-\x7F]'
        .'|[\xC2-\xDF][\x80-\xBF]'
        .'|[\xE0][\xA0-\xBF][\x80-\xBF]'
        .'|[\xE1-\xEC][\x80-\xBF]{2}'
        .'|[\xED][\x80-\x9F][\x80-\xBF]'
        .'|[\xEE-\xEF][\x80-\xBF]{2}'
        .'|[\xF0][\x90-\xBF][\x80-\xBF]{2}'
        .'|[\xF1-\xF3][\x80-\xBF]{3}'
        .'|[\xF4][\x80-\x8F][\x80-\xBF]{2}'
        .')/';

    public static function cut(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr(self::stripControls($value), 0, $limit, 'UTF-8');
    }

    public static function line(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = self::stripControls($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        $value = trim($value);

        return mb_substr($value, 0, $limit, 'UTF-8');
    }

    private static function stripControls(string $value): string
    {
        // C0 (0x00..0x1F) and DEL (0x7F): single bytes, never part of a
        // UTF-8 multibyte sequence.
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';

        // C1 codepoints U+0080..U+009F: the two-byte sequences
        // \xC2\x80 .. \xC2\x9F.
        $value = preg_replace('/\xC2[\x80-\x9F]/', '', $value) ?? '';

        // Drop any stray byte (including a stray 0x80..0x9F) by keeping
        // only well-formed UTF-8 sequences. This never touches the
        // continuation bytes of a real sequence.
        $sequences = [];
        if (preg_match_all(self::UTF8_SEQUENCE, $value, $sequences) !== false) {
            $value = implode('', $sequences[0]);
        }

        return $value;
    }
}
