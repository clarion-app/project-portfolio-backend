<?php

namespace Tests\Feature\Settings;

use ClarionApp\ProjectPortfolio\Describe\DescriptionState;
use ClarionApp\ProjectPortfolio\Notes\NoteState;
use ClarionApp\ProjectPortfolio\Portfolio\ActionRefusal;
use ClarionApp\ProjectPortfolio\Portfolio\PathRefusal;
use ClarionApp\ProjectPortfolio\Pull\PullState;
use ClarionApp\ProjectPortfolio\Settings\NodeSettingRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every fixed sentence the API can send about adding, moving, pulling,
 * descriptions, change notes and node settings fits its 255-character
 * limit and sends people to the screen, never to the node's configuration
 * variables. The sentences are read as the running code holds them (enum
 * messages and the classes' sentence tables), not from source text.
 */
class SentencesTest extends TestCase
{
    /** @return array<string, array{0: string, 1: array<string, string>}> source, its sentences by code */
    public static function sources(): array
    {
        return [
            'PathRefusal'        => ['PathRefusal', self::enumMessages(PathRefusal::cases())],
            'ActionRefusal'      => ['ActionRefusal', self::constant(ActionRefusal::class, 'SENTENCES')],
            'PullState'          => ['PullState', self::constant(PullState::class, 'STATE_SENTENCES')],
            'DescriptionState'   => ['DescriptionState', DescriptionState::SENTENCES],
            'NoteState'          => ['NoteState', NoteState::SENTENCES],
            'NodeSettingRefusal' => ['NodeSettingRefusal', self::enumMessages(NodeSettingRefusal::cases())],
        ];
    }

    #[Test]
    #[DataProvider('sources')]
    public function every_sentence_fits_and_names_no_configuration(string $source, array $sentences): void
    {
        $this->assertNotEmpty($sentences, "premise: {$source} has sentences");

        foreach ($sentences as $code => $sentence) {
            $this->assertIsString($sentence, "{$source} {$code}");
            $this->assertNotSame('', $sentence, "{$source} {$code}");
            $this->assertLessThanOrEqual(255, mb_strlen($sentence), "{$source} {$code} is at most 255 characters");
            $this->assertStringNotContainsString('PROJECT_PORTFOLIO_', $sentence, "{$source} {$code} names no configuration variable");
            $this->assertStringNotContainsString('by its configuration', $sentence, "{$source} {$code} does not send people to the configuration");
        }
    }

    #[Test]
    public function the_sentences_about_node_settings_point_to_the_screen(): void
    {
        $screen = 'Portfolio settings screen';
        $this->assertStringContainsString($screen, PathRefusal::NoAllowedLocations->message());
        $this->assertStringContainsString($screen, PathRefusal::OutsideAllowed->message());
        $this->assertStringContainsString($screen, ActionRefusal::sentence('pulling_off_node'));
        $this->assertStringContainsString($screen, self::constant(PullState::class, 'STATE_SENTENCES')['off_node']);
        $this->assertStringContainsString($screen, DescriptionState::SENTENCES['limits_zero']);
        $this->assertStringContainsString($screen, NoteState::SENTENCES['limits_zero']);
    }

    /**
     * @param list<\UnitEnum> $cases
     * @return array<string, string>
     */
    private static function enumMessages(array $cases): array
    {
        $messages = [];
        foreach ($cases as $case) {
            $messages[$case->value] = $case->message();
        }

        return $messages;
    }

    /** The value of a class constant as the running code holds it (it may be private). */
    private static function constant(string $class, string $name): array
    {
        return (new \ReflectionClassConstant($class, $name))->getValue();
    }
}
