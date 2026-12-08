<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-P1 (first-check half): the plain-directory facts a check stores, driven
 * through the real scan path (POST /projects plus the queued check). The
 * listing comes from the temporary bare repository; vendor, node_modules
 * and .gitignore'd files are not counted, and the file cap is 5,000.
 */
class PlainDirectoryTest extends TestCase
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

    public function test_the_newest_mtime_file_count_and_last_change_at(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $ts = $this->mtimeDaysAgo(10);
        foreach (['a.txt', 'b.txt', 'c.txt'] as $name) {
            file_put_contents($dir.'/'.$name, $name);
            $this->touchDate($dir.'/'.$name, $ts);
        }
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame('plain', $row['kind']);
        $this->assertSame(3, (int) $row['file_count']);
        $this->assertSame($this->utc($ts), $row['plain_newest_mtime']);
        $this->assertSame($this->utc($ts), $row['last_change_at'], 'last_change_at is the newest mtime');
        $this->assertSame('quiet', $this->show()['activity_state'], '10 days old is quiet (active is within 7 days)');
    }

    public function test_an_empty_directory_has_last_change_at_equal_to_first_seen_at(): void
    {
        $dir = $this->fixtures->plainDir('empty');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(0, (int) $row['file_count']);
        $this->assertNull($row['plain_newest_mtime'], 'no newest mtime for an empty directory');
        $this->assertSame($row['first_seen_at'], $row['last_change_at'], 'last_change_at is first_seen_at for an empty directory');
        $this->assertSame('active', $this->show()['activity_state']);
    }

    public function test_5001_files_are_capped_at_5000(): void
    {
        $dir = $this->fixtures->plainDir('big');
        for ($i = 0; $i < 5001; $i++) {
            file_put_contents($dir."/f{$i}.txt", (string) $i);
        }
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame(5000, (int) $row['file_count'], 'the count is capped at 5,000');
        $this->assertTrue((bool) $row['file_count_capped'], 'more than 5,000 were offered, so the capped flag is set');
    }

    public function test_vendor_node_modules_and_gitignored_files_are_not_counted(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        file_put_contents($dir.'/a.txt', 'a');
        file_put_contents($dir.'/b.txt', 'b');
        file_put_contents($dir.'/.gitignore', "ignored.txt\n");
        file_put_contents($dir.'/ignored.txt', 'x');
        mkdir($dir.'/vendor', 0700, true);
        file_put_contents($dir.'/vendor/x.txt', 'x');
        mkdir($dir.'/node_modules', 0700, true);
        file_put_contents($dir.'/node_modules/y.txt', 'y');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        // a.txt, b.txt and .gitignore itself; ignored.txt, vendor and
        // node_modules are not counted.
        $this->assertSame(3, (int) $row['file_count']);
    }

    public function test_a_twenty_day_old_directory_is_quiet(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        $ts = $this->mtimeDaysAgo(20);
        foreach (['a.txt', 'b.txt'] as $name) {
            file_put_contents($dir.'/'.$name, $name);
            $this->touchDate($dir.'/'.$name, $ts);
        }
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame($this->utc($ts), $row['last_change_at']);
        $this->assertSame('quiet', $this->show()['activity_state'], '20 days old is quiet');
    }

    // ------------------------------------------------------------------

    /** A unix timestamp $days before now (noon UTC). */
    private function mtimeDaysAgo(int $days): int
    {
        return Carbon::now('UTC')->subDays($days)->setTime(12, 0, 0)->getTimestamp();
    }

    /** Set a file's mtime to a unix timestamp. */
    private function touchDate(string $path, int $ts): void
    {
        $process = new Process(['touch', '-d', '@'.$ts, $path]);
        $process->setTimeout(30);
        $process->mustRun();
    }

    /** Format a unix timestamp as the app stores it (UTC). */
    private function utc(int $ts): string
    {
        return Carbon::createFromTimestamp($ts, 'UTC')->format('Y-m-d H:i:s');
    }
}
