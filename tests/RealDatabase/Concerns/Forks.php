<?php

namespace Tests\RealDatabase\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Forked processes for the real-engine concurrency tests, adapted from
 * plaid-integration-backend's MakesHealthLinks.
 *
 * For a RealDatabaseTestCase. Children reconnect on their own connections,
 * keep the inherited PDO handles alive and end with SIGKILL, so neither the
 * harness's teardown nor a PDO destructor runs in them.
 */
trait Forks
{
    private const CHILD_TIMEOUT_SECONDS = 90;

    /** PDO handles a child must keep alive (never closed in a child). */
    private static array $inherited = [];

    /** Append one line to a file shared by every process. */
    protected static function logLine(string $path, string $line): void
    {
        file_put_contents($path, $line."\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<string> */
    protected static function readLines(string $path): array
    {
        clearstatcache(true, $path);

        return is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    }

    protected function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(4));
        mkdir($dir);

        return $dir;
    }

    protected function removeDir(string $dir): void
    {
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
    }

    /** Keep the inherited PDO handles alive and give this process its own connections. */
    private static function detachConnections(): void
    {
        foreach (DB::getConnections() as $connection) {
            self::$inherited[] = $connection->getRawPdo();
            self::$inherited[] = $connection->getRawReadPdo();
        }
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::reconnect($name);
        }
    }

    /**
     * Fork a child that runs $work on its own connections and writes its
     * result to "{$dir}/{$role}.json". Returns the child's pid.
     *
     * @param callable(): mixed $work
     */
    protected function forkChild(string $dir, string $role, callable $work): int
    {
        if (!function_exists('pcntl_fork')) {
            $this->fail('pcntl is required for the concurrency test');
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->fail('fork failed');
        }
        if ($pid > 0) {
            return $pid;
        }

        $result = ['ok' => false, 'error' => 'did not finish'];
        try {
            self::detachConnections();
            $result = ['ok' => true, 'value' => $work()];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$dir}/{$role}.json", json_encode($result));
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // unreachable
    }

    /** In a child: say "ready" and wait (bounded) for the parent's "go". */
    protected static function awaitGo(string $dir, string $role): void
    {
        touch("{$dir}/ready-{$role}");
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
        while (!is_file("{$dir}/go") && microtime(true) < $deadline) {
            usleep(5_000);
        }
    }

    /** In the parent: wait until every role is ready, then release them together. */
    protected function releaseWhenReady(string $dir, array $roles): void
    {
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
        while (microtime(true) < $deadline) {
            $ready = array_filter($roles, fn (string $role) => is_file("{$dir}/ready-{$role}"));
            if (count($ready) === count($roles)) {
                break;
            }
            usleep(5_000);
        }
        touch("{$dir}/go");
    }

    /** @param array<string, int> $pids */
    protected function waitForChildren(array $pids): void
    {
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS;
        $pending = $pids;
        while ($pending !== [] && microtime(true) < $deadline) {
            foreach ($pending as $role => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    unset($pending[$role]);
                }
            }
            usleep(20_000);
        }
        foreach ($pending as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }

    /** @return array{ok: bool, value?: mixed, error?: string}|null */
    protected function childResult(string $dir, string $role): ?array
    {
        $path = "{$dir}/{$role}.json";

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }
}
