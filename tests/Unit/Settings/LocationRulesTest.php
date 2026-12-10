<?php

namespace Tests\Unit\Settings;

use ClarionApp\ProjectPortfolio\Settings\LocationRules;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The rules for allowed location entries.
 *
 * - normalise() is for screen input only: it trims surrounding U+0020
 *   spaces (nothing else), collapses runs of "/", drops a trailing "/"
 *   (keeping "/" itself), and refuses (null) anything that is not a
 *   string, is empty, is relative, is not valid UTF-8, holds a C0, DEL or
 *   C1 character, has a "." or ".." segment, or is longer than 4,096
 *   bytes.
 * - storedFormValid() is the looser read rule for a saved entry:
 *   absolute, at most 4,096 bytes, valid UTF-8, no control character;
 *   "." and ".." segments are accepted.
 * - fromConfiguration() turns the configured colon-separated value into
 *   the list in effect: PHP trim() per entry (as the allowed roots have
 *   always been read), empty and relative entries dropped, slashes
 *   collapsed, duplicates dropped keeping the first. It also says whether
 *   that list could be saved.
 * - key() is the lowercase hex sha256 of the entry; status() and
 *   wholeDisk() look at the real file system.
 */
class LocationRulesTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/project-portfolio-tests/'.bin2hex(random_bytes(8));
        mkdir($this->base.'/dir', 0755, true);
        file_put_contents($this->base.'/file', 'not a directory');
        symlink('/', $this->base.'/to-root');
        symlink($this->base.'/dir', $this->base.'/to-dir');
    }

    #[After]
    protected function cleanUp(): void
    {
        $this->removeTree($this->base);
    }

    private function removeTree(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $path) {
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    // --- normalise(): refusals ---

    /** @return array<string, array{0: mixed}> */
    public static function refusedInputs(): array
    {
        return [
            'null'                 => [null],
            'an integer'           => [5],
            'a boolean'            => [true],
            'an array'             => [['/srv/code']],
            'empty'                => [''],
            'only spaces'          => ['   '],
            'relative'             => ['srv/code'],
            'relative dot'         => ['./srv'],
            'invalid UTF-8'        => ["/srv/\xFF\xFEcode"],
            'NUL'                  => ["/srv/co\0de"],
            'tab inside'           => ["/srv/co\tde"],
            'trailing tab'         => ["/srv/code\t"],
            'newline inside'       => ["/srv/co\nde"],
            'trailing newline'     => ["/srv/code\n"],
            'carriage return'      => ["/srv/code\r"],
            'DEL'                  => ["/srv/co\x7Fde"],
            'C1 (U+0085)'          => ["/srv/co\u{0085}de"],
            'a . segment'          => ['/srv/./code'],
            'a trailing . segment' => ['/srv/code/.'],
            'a .. segment'         => ['/srv/../code'],
            'a trailing .. segment'=> ['/srv/code/..'],
            '4,097 bytes'          => ['/'.str_repeat('a', 4096)],
            '4,097 bytes, multi-byte' => ['/'.str_repeat('é', 2048)],
        ];
    }

    #[Test]
    #[DataProvider('refusedInputs')]
    public function normalise_refuses(mixed $input): void
    {
        $this->assertNull(LocationRules::normalise($input));
    }

    // --- normalise(): accepted forms ---

    /** @return array<string, array{0: string, 1: string}> */
    public static function acceptedInputs(): array
    {
        $exact = '/'.str_repeat('é', 2047).'x'; // 1 + 4,094 + 1 = 4,096 bytes

        return [
            'plain'                       => ['/srv/code', '/srv/code'],
            'surrounding spaces trimmed'  => ['  /srv/code  ', '/srv/code'],
            'runs of slashes collapsed'   => ['//srv///code', '/srv/code'],
            'trailing slash dropped'      => ['/srv/code/', '/srv/code'],
            'trailing slashes dropped'    => ['/srv/code///', '/srv/code'],
            'the root stays the root'     => ['/', '/'],
            'slashes only become the root'=> ['///', '/'],
            'spaced root'                 => [' / ', '/'],
            'inner spaces kept'           => ['/srv/my code', '/srv/my code'],
            'a dotted name is no segment' => ['/srv/.config/..hidden', '/srv/.config/..hidden'],
            'multi-byte'                  => ['/srv/projets/été', '/srv/projets/été'],
            'exactly 4,096 bytes'         => [$exact, $exact],
            '4,096 bytes after trimming'  => ['  '.$exact.'/ ', $exact],
        ];
    }

    #[Test]
    #[DataProvider('acceptedInputs')]
    public function normalise_accepts_and_returns_the_normalised_path(string $input, string $expected): void
    {
        $this->assertSame($expected, LocationRules::normalise($input));
    }

    #[Test]
    public function the_exact_length_case_is_4096_bytes(): void
    {
        $exact = '/'.str_repeat('é', 2047).'x';
        $this->assertSame(4096, strlen($exact), 'premise: the boundary input is 4,096 bytes');
        $this->assertSame(4096, strlen((string) LocationRules::normalise($exact)));
    }

    // --- storedFormValid(): the looser read rule ---

    #[Test]
    public function stored_form_accepts_absolute_utf8_entries_including_dot_segments(): void
    {
        foreach (['/', '/srv/code', '/srv/./code', '/srv/../code', '/srv/été', '/'.str_repeat('a', 4095)] as $entry) {
            $this->assertTrue(LocationRules::storedFormValid($entry), 'accepted: '.json_encode($entry));
        }
    }

    #[Test]
    public function stored_form_refuses_relative_long_invalid_and_control_entries(): void
    {
        $refused = [
            '',
            'srv/code',
            '/'.str_repeat('a', 4096),
            "/srv/\xFFcode",
            "/srv/co\0de",
            "/srv/co\tde",
            "/srv/code\n",
            "/srv/co\x7Fde",
            "/srv/co\u{0085}de",
        ];

        foreach ($refused as $entry) {
            $this->assertFalse(LocationRules::storedFormValid($entry), 'refused (hex): '.bin2hex($entry));
        }
    }

    // --- fromConfiguration() ---

    #[Test]
    public function the_configured_list_is_split_trimmed_collapsed_and_deduplicated(): void
    {
        $this->assertSame([['/a', '/a/b'], true], LocationRules::fromConfiguration('/a/:/a//b:/a'));
    }

    #[Test]
    public function configured_entries_use_php_trim_and_stay_savable(): void
    {
        // The screen refuses a trailing newline or tab; the configuration
        // has always trimmed them and keeps doing so.
        $this->assertNull(LocationRules::normalise("/a\n"), 'premise: the screen refuses the same input');
        $this->assertNull(LocationRules::normalise("\t/b\t"), 'premise: the screen refuses the same input');

        $this->assertSame([['/a', '/b'], true], LocationRules::fromConfiguration("/a\n:\t/b\t"));
    }

    #[Test]
    public function empty_and_relative_configured_entries_are_dropped(): void
    {
        $this->assertSame([['/c'], true], LocationRules::fromConfiguration(' : relative :: ./x : /c '));
        $this->assertSame([[], true], LocationRules::fromConfiguration(''));
        $this->assertSame([[], true], LocationRules::fromConfiguration('::'));
    }

    #[Test]
    public function configured_roots_collapse_to_one_root(): void
    {
        $this->assertSame([['/'], true], LocationRules::fromConfiguration('//:/'));
    }

    #[Test]
    public function a_configured_dot_segment_is_kept_and_savable(): void
    {
        $this->assertSame([['/srv/./code'], true], LocationRules::fromConfiguration('/srv/./code'));
    }

    #[Test]
    public function a_configured_entry_over_4096_bytes_is_kept_but_unsavable(): void
    {
        $long = '/'.str_repeat('a', 4096);

        [$entries, $savable] = LocationRules::fromConfiguration('/a:'.$long);

        $this->assertSame(['/a', $long], $entries, 'the entry stays in effect');
        $this->assertFalse($savable);
    }

    #[Test]
    public function a_configured_entry_with_an_inner_control_character_is_kept_but_unsavable(): void
    {
        [$entries, $savable] = LocationRules::fromConfiguration("/a:/b\x01c");

        $this->assertSame(['/a', "/b\x01c"], $entries, 'the entry stays in effect');
        $this->assertFalse($savable);
    }

    #[Test]
    public function a_configured_entry_with_invalid_utf8_is_kept_but_unsavable(): void
    {
        [$entries, $savable] = LocationRules::fromConfiguration("/a:/b\xFFc");

        $this->assertSame(['/a', "/b\xFFc"], $entries, 'the entry stays in effect');
        $this->assertFalse($savable);
    }

    #[Test]
    public function more_than_100_configured_entries_are_unsavable_and_100_are_savable(): void
    {
        $hundred = array_map(fn (int $i) => '/srv/p'.$i, range(1, 100));

        [$entries, $savable] = LocationRules::fromConfiguration(implode(':', $hundred));
        $this->assertSame($hundred, $entries);
        $this->assertTrue($savable, '100 entries can be saved');

        $hundredAndOne = [...$hundred, '/srv/p101'];
        [$entries, $savable] = LocationRules::fromConfiguration(implode(':', $hundredAndOne));
        $this->assertSame($hundredAndOne, $entries, 'all 101 stay in effect');
        $this->assertFalse($savable, '101 entries cannot be saved');
    }

    #[Test]
    public function duplicates_after_trimming_count_once_toward_the_cap(): void
    {
        $hundred = array_map(fn (int $i) => '/srv/p'.$i, range(1, 100));

        [$entries, $savable] = LocationRules::fromConfiguration(implode(':', $hundred).':/srv/p1/: /srv/p2');

        $this->assertSame($hundred, $entries);
        $this->assertTrue($savable);
    }

    // --- key() ---

    #[Test]
    public function the_key_is_the_lowercase_hex_sha256_of_the_entry(): void
    {
        foreach (['/', '/srv/code', '/srv/été'] as $entry) {
            $key = LocationRules::key($entry);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
            $this->assertSame(hash('sha256', $entry), $key);
        }

        $this->assertNotSame(LocationRules::key('/a'), LocationRules::key('/b'));
    }

    // --- status() and wholeDisk() on the real file system ---

    #[Test]
    public function status_reads_the_file_system(): void
    {
        $this->assertSame('directory', LocationRules::status($this->base.'/dir'));
        $this->assertSame('directory', LocationRules::status($this->base.'/to-dir'), 'a link to a directory is a directory');
        $this->assertSame('not_found', LocationRules::status($this->base.'/missing'));
        $this->assertSame('not_directory', LocationRules::status($this->base.'/file'));
    }

    #[Test]
    public function whole_disk_is_the_root_or_a_link_to_it(): void
    {
        $this->assertTrue(LocationRules::wholeDisk('/'));
        $this->assertTrue(LocationRules::wholeDisk($this->base.'/to-root'));
        $this->assertFalse(LocationRules::wholeDisk($this->base.'/dir'));
        $this->assertFalse(LocationRules::wholeDisk($this->base.'/to-dir'));
        $this->assertFalse(LocationRules::wholeDisk($this->base.'/missing'));
    }
}
