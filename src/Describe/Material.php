<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * What a description request may carry about one project: the README
 * (`{name, text}`, or null), the manifests (`{name, text}` each, in the
 * fixed manifest order), the top-level names, the recent commit subjects
 * (newest first) and the fingerprint of the README and manifests as read.
 * The texts are already cleaned (invalid UTF-8 replaced, control
 * characters other than newline and tab removed). Never stored.
 */
final class Material
{
    /**
     * @param array{name: string, text: string}|null $readme
     * @param list<array{name: string, text: string}> $manifests
     * @param list<string> $names
     * @param list<string> $subjects
     */
    public function __construct(
        public readonly ?array $readme,
        public readonly array $manifests,
        public readonly array $names,
        public readonly array $subjects,
        public readonly string $fingerprint,
    ) {}

    /**
     * Text as it may be sent: invalid UTF-8 replaced with U+FFFD, and every
     * control character other than newline and tab removed. Binary content
     * therefore never leaves raw.
     */
    public static function clean(string $text): string
    {
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            $text = mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }

        return preg_replace('/[\x{00}-\x{08}\x{0B}-\x{1F}\x{7F}-\x{9F}]/u', '', $text) ?? '';
    }

    /**
     * One line as it may be sent (a name or a subject): cleaned as clean(),
     * with newline and tab removed as well.
     */
    public static function cleanLine(string $text): string
    {
        return str_replace(["\n", "\t"], '', self::clean($text));
    }
}
