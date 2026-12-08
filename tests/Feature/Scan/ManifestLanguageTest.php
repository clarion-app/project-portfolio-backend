<?php

namespace Tests\Feature\Scan;

use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-M1: the manifest a check reads (top level, first match in priority
 * order, only if listed, a regular file, not a link, ≤ 256 KiB) and the
 * languages (from extensions and the manifest hint, sorted by count then
 * name, at most 12). Malformed and oversized manifests are skipped without
 * failing the check; a manifest that is a link or git-ignored is not read.
 */
class ManifestLanguageTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_a_directory_with_no_known_language_is_served_an_empty_list(): void
    {
        // API: languages is always an array; the screens call .length on it.
        $dir = $this->fixtures->plainDir('notes');
        file_put_contents($dir.'/a.txt', 'a');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $this->assertSame([], $this->show()['languages']);
    }

    public function test_composer_json_is_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/composer.json', json_encode(['name' => 'acme/alpha', 'description' => 'A project']));
        file_put_contents($dir.'/a.php', '<?php');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('composer', $row['manifest_kind']);
        $this->assertSame('acme/alpha', $row['manifest_name']);
        $this->assertSame('A project', $row['manifest_description']);
        $this->assertContains('PHP', $this->languages($row));
    }

    public function test_package_json_is_read_with_the_javascript_hint(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/package.json', json_encode(['name' => 'x', 'description' => 'y']));
        file_put_contents($dir.'/a.js', 'console.log(1);');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('npm', $row['manifest_kind']);
        $this->assertContains('JavaScript', $this->languages($row));
    }

    public function test_package_json_with_a_listed_tsconfig_is_type_script(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/package.json', json_encode(['name' => 'x', 'description' => 'y']));
        file_put_contents($dir.'/tsconfig.json', '{}');
        file_put_contents($dir.'/a.ts', 'const x: number = 1;');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('npm', $row['manifest_kind']);
        $this->assertContains('TypeScript', $this->languages($row), 'a listed tsconfig.json makes the hint TypeScript');
    }

    public function test_pyproject_toml_is_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/pyproject.toml', "[project]\nname = \"x\"\ndescription = \"y\"\n");
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('python', $row['manifest_kind']);
        $this->assertSame('x', $row['manifest_name']);
        $this->assertContains('Python', $this->languages($row));
    }

    public function test_cargo_toml_is_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/Cargo.toml', "[package]\nname = \"x\"\ndescription = \"y\"\n");
        file_put_contents($dir.'/a.rs', 'fn main() {}');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('cargo', $row['manifest_kind']);
        $this->assertSame('x', $row['manifest_name']);
        $this->assertContains('Rust', $this->languages($row));
    }

    public function test_go_mod_is_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/go.mod', "module example.com/x\n\ngo 1.22\n");
        file_put_contents($dir.'/a.go', 'package main');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('go', $row['manifest_kind']);
        $this->assertSame('example.com/x', $row['manifest_name']);
        $this->assertNull($row['manifest_description'], 'go.mod has no description');
        $this->assertContains('Go', $this->languages($row));
    }

    public function test_the_first_manifest_in_priority_order_wins(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/composer.json', json_encode(['name' => 'composer-wins']));
        file_put_contents($dir.'/package.json', json_encode(['name' => 'npm-loses']));
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('composer', $row['manifest_kind'], 'composer.json beats package.json');
        $this->assertSame('composer-wins', $row['manifest_name']);
    }

    public function test_a_malformed_manifest_is_skipped_and_the_next_is_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/composer.json', '{"name": "not valid json');
        file_put_contents($dir.'/package.json', json_encode(['name' => 'npm-fallback']));
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('npm', $row['manifest_kind'], 'a malformed manifest is skipped; the next in priority is read');
        $this->assertSame('npm-fallback', $row['manifest_name']);
        $this->assertCheckCompleted();
    }

    public function test_an_oversized_manifest_is_skipped_and_the_next_is_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        // Over 256 KiB: a name plus padding.
        file_put_contents($dir.'/composer.json', json_encode(['name' => 'big', 'readme' => str_repeat('x', 300 * 1024)]));
        file_put_contents($dir.'/package.json', json_encode(['name' => 'npm-fallback']));
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('npm', $row['manifest_kind'], 'an oversized manifest is skipped; the next in priority is read');
        $this->assertSame('npm-fallback', $row['manifest_name']);
        $this->assertCheckCompleted();
    }

    public function test_a_manifest_that_is_a_link_is_not_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $target = $this->fixtures->root().'/composer-target.json';
        file_put_contents($target, json_encode(['name' => 'linked']));
        $this->fixtures->symlink($dir, 'composer.json', $target);
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNull($row['manifest_kind'], 'a manifest that is a link is not read');
    }

    public function test_a_git_ignored_manifest_is_not_read(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/.gitignore', "package.json\n");
        file_put_contents($dir.'/package.json', json_encode(['name' => 'ignored']));
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertNull($row['manifest_kind'], 'a git-ignored manifest is not listed, so it is not read');
    }

    public function test_markup_and_control_characters_are_kept_as_cut_text(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        // Markup is kept; control characters are stripped by TextCut.
        file_put_contents($dir.'/package.json', json_encode(['name' => "<script>alert(1)</script>\x01\x02ok"]));
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('npm', $row['manifest_kind']);
        $this->assertSame('<script>alert(1)</script>ok', $row['manifest_name'], 'markup is kept, control characters are stripped');
    }

    public function test_languages_are_sorted_by_count_then_name(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        foreach (['a.php', 'b.php', 'c.php'] as $name) {
            file_put_contents($dir.'/'.$name, 'x');
        }
        foreach (['a.ts', 'b.ts'] as $name) {
            file_put_contents($dir.'/'.$name, 'x');
        }
        file_put_contents($dir.'/a.py', 'x');
        file_put_contents($dir.'/a.rb', 'x');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(['PHP', 'TypeScript', 'Python', 'Ruby'], $this->languages($row), 'sorted by count desc, then name (Python before Ruby)');
    }

    public function test_languages_are_capped_at_12(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        // Thirteen distinct languages, one file each.
        $extensions = ['c', 'cs', 'clj', 'ex', 'erl', 'fs', 'go', 'hs', 'java', 'kt', 'lua', 'rs', 'scala'];
        foreach ($extensions as $i => $ext) {
            file_put_contents($dir."/f{$i}.{$ext}", 'x');
        }
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(
            ['C', 'C#', 'Clojure', 'Elixir', 'Erlang', 'F#', 'Go', 'Haskell', 'Java', 'Kotlin', 'Lua', 'Rust'],
            $this->languages($row),
            'at most 12 languages, the name-ascending smallest of the thirteen'
        );
    }

    public function test_dockerfile_and_makefile_are_languages_by_name(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/Dockerfile', 'FROM scratch');
        file_put_contents($dir.'/Makefile', 'all:\n\techo hi\n');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(['Dockerfile', 'Makefile'], $this->languages($row), 'Dockerfile and Makefile are languages by name');
    }

    // ------------------------------------------------------------------

    /** The stored languages column (a JSON array) decoded. */
    private function languages(array $row): array
    {
        return $row['languages'] === null ? [] : json_decode((string) $row['languages'], true);
    }
}
