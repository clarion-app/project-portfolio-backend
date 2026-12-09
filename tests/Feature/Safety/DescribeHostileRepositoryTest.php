<?php

namespace Tests\Feature\Safety;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Describe\Concerns\DescribeJourney;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ModelStandIn\ModelStandIn;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * A description run on a hostile repository (its configuration names the
 * marker program as fsmonitor, filter, pager, gpg program or hook) reads
 * the material, reads the commit subjects and asks the model, and the
 * marker program never runs.
 */
class DescribeHostileRepositoryTest extends TestCase
{
    use ScanChecks;
    use DescribeJourney;

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->stopStandIns();
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    /** @return array<string, array{0: callable}> */
    public static function hostileVectors(): array
    {
        return [
            'fsmonitor' => [static function (string $dir): void {
                self::config($dir, 'core.fsmonitor', self::markerScript());
            }],
            'filter' => [static function (string $dir): void {
                file_put_contents($dir.'/.git/info/attributes', "* filter=hostile\n");
                self::config($dir, 'hostile.clean', self::markerScript());
                self::config($dir, 'hostile.smudge', self::markerScript());
            }],
            'pager' => [static function (string $dir): void {
                self::config($dir, 'core.pager', self::markerScript());
            }],
            'gpg' => [static function (string $dir): void {
                self::config($dir, 'log.showSignature', 'true');
                self::config($dir, 'gpg.program', self::markerScript());
            }],
            'hooks' => [static function (string $dir): void {
                $hooks = $dir.'/pp-hooks-'.bin2hex(random_bytes(4));
                mkdir($hooks, 0700, true);
                foreach (['post-index-change', 'post-checkout', 'reference-transaction'] as $hook) {
                    file_put_contents($hooks.'/'.$hook, "#!/bin/sh\n".escapeshellarg(self::markerScript())." \"$*\"\n");
                    chmod($hooks.'/'.$hook, 0700);
                }
                self::config($dir, 'core.hooksPath', $hooks);
            }],
        ];
    }

    #[DataProvider('hostileVectors')]
    #[Test]
    public function a_description_run_never_starts_the_program_a_hostile_repository_names(callable $apply): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "The finch tool.\n");
        file_put_contents($dir.'/main.c', 'int main(){}');
        $this->fixtures->commit($dir, 'Second subject');
        $apply($dir);
        $this->allowRoots($dir);
        $id = $this->addAndCheck($dir);
        $this->clearMarker($dir);
        [$s] = $this->chosenStandIn([ModelStandIn::ok('A finch tool.')]);

        $this->assertSame('queued', $this->describeAndWork());

        $requests = $s->requests();
        $this->assertCount(1, $requests, 'premise: the project was requested');
        $this->assertStringContainsString('Second subject', self::requestText($requests[0]), 'premise: the commit subjects were read');
        $this->assertSame('A finch tool.', $this->projectRow($id)['description'], 'premise: described');
        $this->assertFalse($this->markerRan($dir), 'the program the repository names never runs');
    }

    // ------------------------------------------------------------------

    private static function markerScript(): string
    {
        return __DIR__.'/../../Support/bin/marker';
    }

    private static function marker(string $dir): string
    {
        // The marker's fallback log is derived from its cwd (the project path).
        return '/tmp/pp-marker-'.substr(hash('sha256', $dir), 0, 20).'.log';
    }

    private static function config(string $dir, string $key, string $value): void
    {
        $process = new Process(
            ['git', 'config', $key, $value],
            $dir,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->setTimeout(60);
        $process->mustRun();
    }

    private function clearMarker(string $dir): void
    {
        @unlink(self::marker($dir));
    }

    private function markerRan(string $dir): bool
    {
        return is_file(self::marker($dir));
    }
}
