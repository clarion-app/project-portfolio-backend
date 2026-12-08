<?php

namespace Tests\Feature\Safety;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-S3: secret-pattern files are counted by git but never opened by
 * Clarion. A check on a repository whose untracked `.env`, `*.pem`,
 * `id_*` and `credentials*` files (and files under `vendor` /
 * `node_modules`) are mode 000 still succeeds (a non-root open would
 * fail); a FIFO named `.env.local` does not hang the check; and a
 * tracked `.env` holding a unique token appears in no stored column and
 * in no published payload.
 */
class SecretFilesTest extends TestCase
{
    use ScanChecks;

    private ProjectFixtures $fixtures;

    /** Paths this test chmods to 000, mapped to their original mode, restored in tearDown. */
    private array $modeRestores = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        foreach ($this->modeRestores as $path => $mode) {
            @chmod($path, $mode);
        }
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    /** Chmod a single file to 000, remembering its mode so tearDown restores it. */
    private function chmod000File(string $path): void
    {
        $this->modeRestores[$path] = fileperms($path) & 0777;
        chmod($path, 0000);
    }

    public function test_untracked_secret_pattern_files_made_mode_000_do_not_fail_the_check(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root: mode 000 does not block reads, so the proof cannot be produced');
        }

        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        // Untracked secret-pattern files, an ignored file, and files under
        // vendor / node_modules — all made unreadable.
        $secretFiles = [
            '.env'             => 'SECRET='.bin2hex(random_bytes(8))."\n",
            'x.pem'            => 'PEM-KEY\n',
            'id_rsa'           => 'RSA-KEY\n',
            'credentials.json' => '{"user":"x"}'."\n",
        ];
        foreach ($secretFiles as $name => $content) {
            file_put_contents($dir.'/'.$name, $content);
        }
        file_put_contents($dir.'/.gitignore', "ignored-secret.txt\n");
        file_put_contents($dir.'/ignored-secret.txt', 'IGNORED\n');
        mkdir($dir.'/vendor', 0700, true);
        file_put_contents($dir.'/vendor/v.txt', 'v');
        mkdir($dir.'/node_modules', 0700, true);
        file_put_contents($dir.'/node_modules/n.txt', 'n');
        foreach (array_keys($secretFiles) as $name) {
            $this->chmod000File($dir.'/'.$name);
        }
        $this->chmod000File($dir.'/ignored-secret.txt');
        $this->chmod000File($dir.'/vendor/v.txt');
        $this->chmod000File($dir.'/node_modules/n.txt');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        $row = $this->locationRow($this->lastProjectId);
        $this->assertNotNull($row['last_checked_at'], 'the check must succeed even though the secret files are unreadable');
        $this->assertNull($row['error_code'], 'an unreadable secret-pattern file must not fail the check');
        // The files are still mode 000 (Clarion did not chmod them).
        $this->assertSame(0, fileperms($dir.'/.env') & 0777, 'the .env is still mode 000');
    }

    public function test_a_fifo_named_env_local_does_not_hang_the_check(): void
    {
        $dir = $this->fixtures->gitRepo('repo', 'README.md', "hello\n");
        $this->fixtures->fifo($dir, '.env.local');
        $this->allowRoots($dir);

        $start = microtime(true);
        $this->addAndCheck($dir);
        $this->assertLessThan(30, microtime(true) - $start, 'a FIFO named .env.local must not hang the check');

        $row = $this->locationRow($this->lastProjectId);
        $this->assertNotNull($row['last_checked_at'], 'the check must complete');
    }

    public function test_a_tracked_env_holding_a_unique_token_appears_nowhere(): void
    {
        $bridge = $this->enableRecordingBridge();
        $token = 'TRACKED-SECRET-'.bin2hex(random_bytes(8));
        $dir = $this->fixtures->gitRepo('repo', null);
        // A tracked .env holding a unique token (left readable: chmod would
        // change its ctime, and git itself may re-read it).
        file_put_contents($dir.'/.env', $token."\n");
        $this->fixtures->commit($dir, 'add env');
        $this->allowRoots($dir);

        $this->addAndCheck($dir);

        foreach (['project_portfolio_projects', 'project_portfolio_locations'] as $table) {
            foreach (DB::table($table)->get() as $record) {
                foreach ((array) $record as $value) {
                    $this->assertTokenAbsent($token, $value, "a {$table} column");
                }
            }
        }
        $this->assertTokenAbsent($token, $bridge->allPayloadText(), 'a published payload');
    }

    // ------------------------------------------------------------------

    private function assertTokenAbsent(string $token, mixed $value, string $where): void
    {
        $haystack = is_scalar($value) ? (string) $value : (string) json_encode($value);
        $this->assertFalse(str_contains($haystack, $token), "the token must not appear in {$where}");
    }
}
