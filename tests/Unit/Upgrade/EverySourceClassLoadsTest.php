<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\SourceClassScan;

/**
 * Every class, interface, trait and enum under src/ loads on the framework
 * line the tests run on. A method whose signature no longer matches the
 * framework class or interface it overrides or implements is a fatal error
 * when its class loads, whether or not any test uses that class.
 *
 * The files are found by name only, one data set per file, so a file added
 * later is covered without changing this test. Each class is loaded in a PHP
 * process of its own, because a fatal error ends the process that loads the
 * class and cannot be caught here. That process uses the autoloader of the
 * package this test file belongs to, and defines the host application's
 * App\Http\Controllers\Controller as Tests\TestCase does.
 *
 * Deprecations are not reported by the child: on an older framework line
 * under a newer PHP the framework's own classes raise them, and they do not
 * stop a class from loading. Fatal and compile errors still reach its
 * standard error and end it with a non-zero exit code.
 */
class EverySourceClassLoadsTest extends TestCase
{
    use SourceClassScan;

    /** The child: load the class named in argv[2] with the autoloader in argv[1]; exit 3 when it is not found. */
    private static function loader(): string
    {
        return 'require $argv[1]; '
            .self::hostControllerStub()
            .' $c = $argv[2];'
            .' exit(class_exists($c) || interface_exists($c) || trait_exists($c) || enum_exists($c) ? 0 : 3);';
    }

    /** @return array<string, array{0: string}> */
    public static function sourceFiles(): array
    {
        $sets = [];
        foreach (self::sourceClassFiles() as $relative => $class) {
            $sets[$relative] = [$class];
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('sourceFiles')]
    public function the_file_loads_as_the_class_it_is_named_after_in_a_fresh_process(string $class): void
    {
        $process = new Process(
            [
                PHP_BINARY,
                '-d', 'display_errors=stderr',
                '-d', 'log_errors=0',
                '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED),
                '-r', self::loader(),
                dirname(__DIR__, 3).'/vendor/autoload.php',
                $class,
            ],
            null,
            null,
            null,
            60,
        );
        $process->run();

        $stderr = $process->getErrorOutput().$process->getOutput();
        $this->assertSame(
            0,
            $process->getExitCode(),
            "{$class} loads in a fresh process (exit 3: not found); the process said:\n{$stderr}",
        );
        $this->assertSame('', $process->getErrorOutput(), "{$class} loads without an error or warning:\n{$stderr}");
    }

    #[Test]
    public function there_is_one_data_set_for_each_class_file_the_scan_found(): void
    {
        $files = self::sourceClassFiles();
        $this->assertNotEmpty($files, 'fixture sanity: the scan found class files under src/');

        $this->assertSame(count($files), count(self::sourceFiles()), 'as many data sets as the scan found files');
        $this->assertSame(array_keys($files), array_keys(self::sourceFiles()), 'one data set per file found, named after the file');
    }
}
