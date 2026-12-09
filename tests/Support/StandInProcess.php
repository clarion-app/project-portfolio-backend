<?php

namespace Tests\Support;

use RuntimeException;

/**
 * One long-running local process a test starts and must stop: a `php -S`
 * stand-in, a TCP listener or an `sshd`. Started with proc_open (no shell),
 * its output in a file, stopped with TERM then KILL, and reaped.
 *
 * Also the process-table reads the pull tests use to prove nothing was
 * left behind: every process whose command line names a directory or a
 * port.
 */
final class StandInProcess
{
    /** @var resource|null */
    private $process;

    private ?int $pid;

    /**
     * @param list<string>               $command
     * @param array<string, string>|null $env     null = the test's own environment
     */
    private function __construct(array $command, string $cwd, string $outputFile, ?array $env)
    {
        $process = proc_open(
            $command,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $outputFile, 'a'],
                2 => ['file', $outputFile, 'a'],
            ],
            $pipes,
            $cwd,
            $env,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('could not start '.$command[0]);
        }
        $this->process = $process;
        $this->pid = (int) proc_get_status($process)['pid'];
    }

    /**
     * @param list<string>               $command
     * @param array<string, string>|null $env
     */
    public static function start(array $command, string $cwd, string $outputFile, ?array $env = null): self
    {
        return new self($command, $cwd, $outputFile, $env);
    }

    public function pid(): ?int
    {
        return $this->pid;
    }

    public function running(): bool
    {
        return $this->process !== null && proc_get_status($this->process)['running'];
    }

    /** Wait until 127.0.0.1:$port accepts a connection (false when the process ended or the time ran out). */
    public function waitUntilListening(int $port, float $seconds = 10.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if (!$this->running()) {
                return false;
            }
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return true;
            }
            usleep(50000);
        }

        return false;
    }

    /** TERM, then KILL after 3 s; reap; wait until /proc forgets the pid. Safe to call twice. */
    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }
        $process = $this->process;
        $pid = $this->pid;
        $this->process = null;
        $this->pid = null;

        if (proc_get_status($process)['running']) {
            foreach ($pid !== null ? self::childrenOf($pid) : [] as $child) {
                @posix_kill($child, 15);
            }
            proc_terminate($process, 15);
            $deadline = microtime(true) + 3.0;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(20000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
                $deadline = microtime(true) + 2.0;
                while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                    usleep(20000);
                }
            }
        }
        proc_close($process);

        if ($pid !== null) {
            $deadline = microtime(true) + 2.0;
            while (is_dir('/proc/'.$pid) && microtime(true) < $deadline) {
                usleep(20000);
            }
        }
    }

    /** A port on 127.0.0.1 nothing listens on at the moment of asking. */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("no free port: {$error}");
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * The processes (other than this PHP process) whose command line
     * contains $needle, as "pid: command line" strings.
     *
     * @return list<string>
     */
    public static function naming(string $needle): array
    {
        $found = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $pid = (int) basename(dirname($file));
            if ($pid === getmypid()) {
                continue;
            }
            $cmdline = @file_get_contents($file);
            if ($cmdline === false || $cmdline === '') {
                continue;
            }
            $line = trim(str_replace("\0", ' ', $cmdline));
            if (str_contains($line, $needle)) {
                $found[] = $pid.': '.$line;
            }
        }

        return $found;
    }

    /**
     * The `git`, `git-remote-*`, `ssh`, `sshd`, `timeout`, `setsid` and
     * `php -S` processes whose command line names $needle (a test's
     * directory or port).
     *
     * @return list<string>
     */
    public static function leftOver(string $needle): array
    {
        return array_values(array_filter(
            self::naming($needle),
            static fn (string $line): bool => preg_match('~^\d+: (\S*/)?(git|git-remote-\S+|git-upload-pack|ssh|sshd|sshd-session|timeout|setsid|sh|php)\b~', $line) === 1,
        ));
    }

    /** @return list<int> the direct children of $pid */
    public static function childrenOf(int $pid): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
            $fields = @file_get_contents($stat);
            if ($fields === false) {
                continue;
            }
            $rest = explode(' ', trim(substr($fields, strrpos($fields, ')') + 2)));
            if ((int) ($rest[1] ?? 0) === $pid) {
                $children[] = (int) basename(dirname($stat));
            }
        }

        return $children;
    }
}
