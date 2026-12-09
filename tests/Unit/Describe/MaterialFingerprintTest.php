<?php

namespace Tests\Unit\Describe;

use ClarionApp\ProjectPortfolio\Describe\MaterialFingerprint;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The material fingerprint is a domain-tagged SHA-256 over each part's
 * name, byte length and bytes (README first, then the manifests in the
 * order given), NUL-separated. It covers no path, node, listing or
 * commit, so the same README and manifests give the same value anywhere.
 * It always returns a hash: deciding that an empty listing has none is
 * the caller's job.
 */
class MaterialFingerprintTest extends TestCase
{
    private const HEX64 = '/^[0-9a-f]{64}$/';

    #[Test]
    public function it_is_the_domain_tagged_sha256_of_each_part_s_name_length_and_bytes(): void
    {
        $readme = ['name' => 'README.md', 'text' => "# Tool\nDoes things.\n"];
        $manifests = [
            ['name' => 'composer.json', 'text' => '{"name":"a/b"}'],
            ['name' => 'package.json', 'text' => '{"name":"b"}'],
        ];

        $expected = hash('sha256', implode("\0", [
            'project-portfolio/material/v1',
            'README.md', (string) strlen($readme['text']), $readme['text'],
            'composer.json', '14', '{"name":"a/b"}',
            'package.json', '12', '{"name":"b"}',
        ]));

        $this->assertSame($expected, MaterialFingerprint::of($readme, $manifests));
    }

    #[Test]
    public function it_always_returns_a_64_hex_hash_also_with_no_readme_and_no_manifests(): void
    {
        $this->assertMatchesRegularExpression(self::HEX64, MaterialFingerprint::of(null, []), 'no README, no manifests');
        $this->assertMatchesRegularExpression(self::HEX64, MaterialFingerprint::of(['name' => 'README', 'text' => 'x'], []), 'README only');
        $this->assertMatchesRegularExpression(self::HEX64, MaterialFingerprint::of(null, [['name' => 'go.mod', 'text' => 'module x']]), 'manifest only');
        $this->assertSame(
            hash('sha256', 'project-portfolio/material/v1'),
            MaterialFingerprint::of(null, []),
            'with no parts it is the hash of the domain tag alone'
        );
    }

    #[Test]
    public function the_same_content_gives_the_same_value(): void
    {
        $a = MaterialFingerprint::of(['name' => 'README.md', 'text' => 'Same'], [['name' => 'composer.json', 'text' => '{}']]);
        $b = MaterialFingerprint::of(['name' => 'README.md', 'text' => 'Same'], [['name' => 'composer.json', 'text' => '{}']]);

        $this->assertMatchesRegularExpression(self::HEX64, $a);
        $this->assertSame($a, $b);
    }

    #[Test]
    public function any_readme_or_manifest_byte_changes_the_value(): void
    {
        $readme = str_repeat('readme line ', 200);
        $manifest = '{"name":"vendor/tool","description":"x"}';
        $base = MaterialFingerprint::of(['name' => 'README.md', 'text' => $readme], [['name' => 'composer.json', 'text' => $manifest]]);
        $this->assertMatchesRegularExpression(self::HEX64, $base);

        $variants = [
            'one README byte in the middle'  => [substr_replace($readme, 'X', 1000, 1), $manifest],
            'one README byte appended'       => [$readme.' ', $manifest],
            'the last README byte removed'   => [substr($readme, 0, -1), $manifest],
            'one manifest byte changed'      => [$readme, str_replace('"x"', '"y"', $manifest)],
            'one manifest byte appended'     => [$readme, $manifest."\n"],
        ];
        foreach ($variants as $label => [$r, $m]) {
            $this->assertNotSame(
                $base,
                MaterialFingerprint::of(['name' => 'README.md', 'text' => $r], [['name' => 'composer.json', 'text' => $m]]),
                $label
            );
        }
    }

    #[Test]
    public function names_and_framing_are_part_of_the_value(): void
    {
        $values = [
            'README.md'                    => MaterialFingerprint::of(['name' => 'README.md', 'text' => 'abc'], []),
            'README.rst, same bytes'       => MaterialFingerprint::of(['name' => 'README.rst', 'text' => 'abc'], []),
            'an empty README'              => MaterialFingerprint::of(['name' => 'README.md', 'text' => ''], []),
            'no README'                    => MaterialFingerprint::of(null, []),
            'a byte moved to the manifest' => MaterialFingerprint::of(['name' => 'README.md', 'text' => 'ab'], [['name' => 'go.mod', 'text' => 'c']]),
            'all bytes in the README'      => MaterialFingerprint::of(['name' => 'README.md', 'text' => 'abc'], [['name' => 'go.mod', 'text' => '']]),
        ];

        foreach ($values as $label => $value) {
            $this->assertMatchesRegularExpression(self::HEX64, $value, $label);
        }
        $this->assertCount(count($values), array_unique($values), 'each variant has its own value: '.json_encode($values));
    }
}
