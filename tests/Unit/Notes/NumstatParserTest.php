<?php

namespace Tests\Unit\Notes;

use ClarionApp\ProjectPortfolio\Notes\NumstatParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `diff --numstat -z --no-renames` output is read as it streams: each entry
 * is `added TAB removed TAB path NUL` (`-` `-` for a binary file), and
 * output may arrive split anywhere.
 *
 * - The totals (files, lines added, lines removed, binary files) cover
 *   every entry read, secret-pattern ones included.
 * - Only the 500 entries with the most changed lines are kept, largest
 *   first, ties by path; a binary entry ranks as 0 lines and is kept by
 *   name while there is room.
 * - A path matching the secret patterns (possibly secret or vendored) is
 *   counted and never kept.
 * - After 50,000 entries the parser wants no more (feed() gives false) and
 *   the result says it was cut short.
 */
class NumstatParserTest extends TestCase
{
    #[Test]
    public function entries_binary_files_and_totals_are_read(): void
    {
        $result = $this->parse(
            "3\t1\tsrc/a.php\0"
            ."10\t0\tREADME.md\0"
            ."-\t-\timg/logo.png\0"
            ."0\t7\told.txt\0"
        );

        $this->assertSame([
            ['path' => 'README.md', 'added' => 10, 'removed' => 0, 'binary' => false],
            ['path' => 'old.txt', 'added' => 0, 'removed' => 7, 'binary' => false],
            ['path' => 'src/a.php', 'added' => 3, 'removed' => 1, 'binary' => false],
            ['path' => 'img/logo.png', 'added' => null, 'removed' => null, 'binary' => true],
        ], $result['entries'], 'largest first by added + removed; binary ranks as 0');
        $this->assertSame(4, $result['total_files']);
        $this->assertSame(13, $result['total_added']);
        $this->assertSame(8, $result['total_removed']);
        $this->assertSame(1, $result['binary_count']);
        $this->assertSame(0, $result['secret_count']);
        $this->assertFalse($result['cut_short']);
    }

    #[Test]
    public function output_split_anywhere_gives_the_same_result(): void
    {
        $output = "3\t1\tsrc/a.php\0"
            ."10\t0\tREADME.md\0"
            ."-\t-\timg/logo.png\0"
            ."12\t2\tdocs/guide with space.md\0";

        $whole = $this->parse($output);
        $this->assertCount(4, $whole['entries'], 'premise: the whole output is read');

        $this->assertSame($whole, $this->parse($output, 1), 'one byte at a time');
        $this->assertSame($whole, $this->parse($output, 7), 'seven bytes at a time');
    }

    #[Test]
    public function a_path_with_tabs_newlines_and_invalid_utf8_is_kept_whole(): void
    {
        $result = $this->parse("2\t2\todd\tname\n.txt\0" ."1\t0\tcaf\xe9.txt\0");

        $this->assertSame(["odd\tname\n.txt", "caf\xe9.txt"], array_column($result['entries'], 'path'));
    }

    #[Test]
    public function secret_and_vendored_names_are_counted_and_not_kept(): void
    {
        $result = $this->parse(
            "1\t0\t.env\0"
            ."500\t0\tvendor/lib/big.php\0"
            ."2\t0\tconfig/id_rsa\0"
            ."-\t-\tcerts/server.pem\0"
            ."4\t1\tsrc/kept.php\0"
        );

        $this->assertSame(['src/kept.php'], array_column($result['entries'], 'path'), 'only the ordinary name is kept');
        $this->assertSame(4, $result['secret_count']);
        $this->assertSame(5, $result['total_files'], 'the totals cover every entry');
        $this->assertSame(507, $result['total_added']);
        $this->assertSame(1, $result['total_removed']);
        $this->assertSame(1, $result['binary_count']);
        foreach ($result['entries'] as $entry) {
            $this->assertStringNotContainsString('vendor', $entry['path']);
            $this->assertStringNotContainsString('.env', $entry['path']);
        }
    }

    #[Test]
    public function only_the_500_largest_are_kept_and_the_totals_cover_all(): void
    {
        $output = '';
        $added = 0;
        for ($i = 1; $i <= 600; $i++) {
            $output .= "{$i}\t1\t".sprintf('f%04d.txt', $i)."\0";
            $added += $i;
        }

        $result = $this->parse($output);

        $this->assertCount(500, $result['entries']);
        $this->assertSame(sprintf('f%04d.txt', 600), $result['entries'][0]['path'], 'the largest first');
        $this->assertSame(sprintf('f%04d.txt', 101), $result['entries'][499]['path'], 'the 100 smallest are left out');
        $this->assertSame(600, $result['total_files']);
        $this->assertSame($added, $result['total_added']);
        $this->assertSame(600, $result['total_removed']);
        $this->assertFalse($result['cut_short'], 'keeping 500 is not cutting short');
    }

    #[Test]
    public function ties_are_broken_by_path(): void
    {
        $output = '';
        // 502 entries of one line each, given in reverse path order.
        for ($i = 501; $i >= 0; $i--) {
            $output .= "1\t0\t".sprintf('p%04d', $i)."\0";
        }

        $result = $this->parse($output);

        $expected = [];
        for ($i = 0; $i < 500; $i++) {
            $expected[] = sprintf('p%04d', $i);
        }
        $this->assertSame($expected, array_column($result['entries'], 'path'), 'equal sizes: the first 500 paths, in path order');
        $this->assertSame(502, $result['total_files']);
    }

    #[Test]
    public function binary_entries_are_kept_by_name_while_there_is_room(): void
    {
        $output = "-\t-\tz-image.png\0"."-\t-\ta-image.png\0";
        for ($i = 1; $i <= 499; $i++) {
            $output .= "1\t0\t".sprintf('t%04d.txt', $i)."\0";
        }

        $result = $this->parse($output);
        $paths = array_column($result['entries'], 'path');

        $this->assertCount(500, $paths);
        $this->assertContains('a-image.png', $paths, 'one binary entry fits');
        $this->assertNotContains('z-image.png', $paths, 'the other does not');
        $this->assertSame('a-image.png', $paths[499], 'binary entries rank last');
        $this->assertSame(2, $result['binary_count']);
        $this->assertSame(501, $result['total_files']);
    }

    #[Test]
    public function exactly_50000_entries_are_read_in_full(): void
    {
        $parser = new NumstatParser();
        $wanted = $parser->feed($this->entries(50000));
        $result = $parser->result();

        $this->assertTrue($wanted, 'the parser still takes output');
        $this->assertSame(50000, $result['total_files']);
        $this->assertFalse($result['cut_short']);
    }

    #[Test]
    public function after_50000_entries_it_wants_no_more_and_says_it_was_cut_short(): void
    {
        $parser = new NumstatParser();
        $wanted = $parser->feed($this->entries(50001));
        $result = $parser->result();

        $this->assertFalse($wanted, 'feed() asks the caller to stop');
        $this->assertTrue($result['cut_short']);
        $this->assertSame(50000, $result['total_files'], 'only 50,000 entries are read');
        $this->assertSame(50000, $result['total_added']);
        $this->assertCount(500, $result['entries']);

        $this->assertFalse($parser->feed("9\t9\tlater.txt\0"), 'still no more wanted');
        $this->assertSame($result, $parser->result(), 'later output changes nothing');
    }

    #[Test]
    public function nothing_read_is_an_empty_result(): void
    {
        $this->assertSame([
            'entries'       => [],
            'total_files'   => 0,
            'total_added'   => 0,
            'total_removed' => 0,
            'binary_count'  => 0,
            'secret_count'  => 0,
            'cut_short'     => false,
        ], $this->parse(''));
    }

    /** @return array<string, mixed> */
    private function parse(string $output, ?int $chunk = null): array
    {
        $parser = new NumstatParser();
        if ($chunk === null) {
            $parser->feed($output);
        } else {
            foreach (str_split($output, $chunk) as $piece) {
                $parser->feed($piece);
            }
        }

        return $parser->result();
    }

    /** $count one-line entries with distinct paths. */
    private function entries(int $count): string
    {
        $output = '';
        for ($i = 0; $i < $count; $i++) {
            $output .= "1\t0\tfile-{$i}.txt\0";
        }

        return $output;
    }
}
