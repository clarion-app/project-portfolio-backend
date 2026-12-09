<?php

namespace Tests\Unit\Notes;

use ClarionApp\ProjectPortfolio\Notes\NoteListingCodec;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A plain directory's starting listing is stored as
 * base64(gzdeflate(the sorted `path NUL size NUL mtime LF` lines)). Paths
 * are kept as the raw bytes listed (invalid UTF-8 included). Above 8 MiB
 * encoded, encode() gives null instead of throwing, so the scan's write
 * never fails because of a listing.
 */
class NoteListingCodecTest extends TestCase
{
    private const CAP_BYTES = 8 * 1024 * 1024;

    #[Test]
    public function the_stored_form_is_base64_of_the_deflated_sorted_lines(): void
    {
        $files = [
            ['path' => 'src/b.php', 'size' => 120, 'mtime' => 1767225660],
            ['path' => 'README.md', 'size' => 6, 'mtime' => 1767225600],
            ['path' => 'a', 'size' => 1, 'mtime' => 1767225720],
        ];

        $encoded = NoteListingCodec::encode($files);

        $this->assertIsString($encoded);
        $this->assertMatchesRegularExpression('#^[A-Za-z0-9+/]*={0,2}$#', $encoded, 'text-safe base64');
        $raw = base64_decode($encoded, true);
        $this->assertIsString($raw, 'valid base64');
        $this->assertSame(
            "README.md\x006\x001767225600\n"
            ."a\x001\x001767225720\n"
            ."src/b.php\x00120\x001767225660\n",
            gzinflate($raw),
            'the sorted lines, deflated'
        );
    }

    #[Test]
    public function a_listing_round_trips_sorted_with_its_raw_byte_names(): void
    {
        $files = [
            ['path' => "caf\xe9.txt", 'size' => 4, 'mtime' => 1767225600],
            ['path' => "\xff\xfe-binary-name", 'size' => 0, 'mtime' => 1767225601],
            ['path' => 'dir/sub/ü.md', 'size' => 12345678901, 'mtime' => 1767225602],
            ['path' => "with space and\ttab", 'size' => 7, 'mtime' => 1767225603],
            ['path' => 'dir', 'size' => 1, 'mtime' => 1767225604],
            ['path' => 'dir/a', 'size' => 2, 'mtime' => 1767225605],
        ];

        $encoded = NoteListingCodec::encode($files);
        $this->assertIsString($encoded, 'premise: the listing is encoded');

        $expected = $files;
        usort($expected, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        $this->assertSame($expected, NoteListingCodec::decode($encoded), 'sorted by path bytes; sizes and mtimes are integers');
    }

    #[Test]
    public function the_order_given_does_not_change_the_stored_form(): void
    {
        $files = [];
        for ($i = 0; $i < 50; $i++) {
            $files[] = ['path' => sprintf('f%03d.txt', $i), 'size' => $i, 'mtime' => 1767225600 + $i];
        }
        $shuffled = $files;
        shuffle($shuffled);
        $reversed = array_reverse($files);

        $encoded = NoteListingCodec::encode($files);
        $this->assertIsString($encoded);
        $this->assertSame($encoded, NoteListingCodec::encode($shuffled));
        $this->assertSame($encoded, NoteListingCodec::encode($reversed));
        $this->assertSame($files, NoteListingCodec::decode($encoded));
    }

    #[Test]
    public function an_empty_listing_round_trips(): void
    {
        $encoded = NoteListingCodec::encode([]);

        $this->assertIsString($encoded);
        $this->assertSame('', gzinflate((string) base64_decode($encoded, true)));
        $this->assertSame([], NoteListingCodec::decode($encoded));
    }

    #[Test]
    public function five_thousand_255_byte_names_stay_under_the_cap(): void
    {
        $files = [];
        for ($i = 0; $i < 5000; $i++) {
            $files[] = ['path' => $this->incompressibleName(255, $i), 'size' => random_int(0, PHP_INT_MAX), 'mtime' => 1767225600 + $i];
        }

        $encoded = NoteListingCodec::encode($files);

        $this->assertIsString($encoded, 'a listing at the file cap with the longest names is stored');
        $this->assertLessThanOrEqual(self::CAP_BYTES, strlen($encoded));

        $expected = $files;
        usort($expected, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $this->assertSame($expected, NoteListingCodec::decode($encoded));
    }

    #[Test]
    public function above_8_mib_encoded_it_gives_null_and_does_not_throw(): void
    {
        // 40,000 incompressible 255-byte names: about 10 MiB deflated, more encoded.
        $files = [];
        for ($i = 0; $i < 40000; $i++) {
            $files[] = ['path' => $this->incompressibleName(255, $i), 'size' => 1, 'mtime' => 1767225600];
        }

        $this->assertNull(NoteListingCodec::encode($files));
    }

    #[Test]
    public function just_under_and_just_over_the_cap(): void
    {
        // Find a listing whose encoding is just over 8 MiB, then drop names until it fits.
        $files = [];
        for ($i = 0; $i < 25000; $i++) {
            $files[] = ['path' => $this->incompressibleName(255, $i), 'size' => 1, 'mtime' => 1767225600];
        }
        $this->assertGreaterThan(self::CAP_BYTES, $this->encodedLength($files), 'premise: 25,000 such names are over the cap');

        $count = count($files);
        while ($this->encodedLength(array_slice($files, 0, $count)) > self::CAP_BYTES) {
            $count -= 250;
        }
        $fits = array_slice($files, 0, $count);
        $over = array_slice($files, 0, $count + 250);
        $this->assertGreaterThan(self::CAP_BYTES, $this->encodedLength($over), 'premise: 250 more names are over the cap');

        $this->assertIsString(NoteListingCodec::encode($fits), 'at most 8 MiB encoded is stored');
        $this->assertNull(NoteListingCodec::encode($over), 'over 8 MiB encoded is refused');
    }

    /** A name of $length bytes with no NUL, LF or slash, mostly random so it does not compress. */
    private function incompressibleName(int $length, int $i): string
    {
        $prefix = sprintf('%06d-', $i);
        $random = strtr(random_bytes($length - strlen($prefix)), "\0\n/", 'abc');

        return $prefix.$random;
    }

    /** The encoded length of a listing in the stored form, computed here independently. */
    private function encodedLength(array $files): int
    {
        $lines = [];
        foreach ($files as $file) {
            $lines[] = $file['path']."\0".$file['size']."\0".$file['mtime']."\n";
        }
        sort($lines, SORT_STRING);

        return strlen(base64_encode((string) gzdeflate(implode('', $lines))));
    }
}
