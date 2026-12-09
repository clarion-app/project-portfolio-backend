<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A TCP listener on 127.0.0.1 that accepts every connection and never
 * answers (PullStandIns/silent-listener.php in its own PHP process): a
 * `git://` remote that hangs, so only a time limit ends the fetch.
 */
final class SilentListener
{
    private string $dir;

    private int $port = 0;

    private ?StandInProcess $process = null;

    private function __construct()
    {
        $this->dir = sys_get_temp_dir().'/pp-silent-listener-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir.'/accepted.log', '');

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->port = StandInProcess::freePort();
            $this->process = StandInProcess::start(
                [PHP_BINARY, __DIR__.'/PullStandIns/silent-listener.php', (string) $this->port, $this->dir.'/accepted.log'],
                $this->dir,
                $this->dir.'/listener.out',
            );
            if ($this->process->waitUntilListening($this->port)) {
                // The readiness probe was accepted too; start counting after it.
                usleep(100000);
                file_put_contents($this->dir.'/accepted.log', '');
                $listener = $this;
                register_shutdown_function(static function () use ($listener): void {
                    $listener->stop();
                });

                return;
            }
            $this->process->stop();
        }

        throw new RuntimeException('the silent listener did not start: '.@file_get_contents($this->dir.'/listener.out'));
    }

    public static function start(): self
    {
        return new self();
    }

    public function port(): int
    {
        return $this->port;
    }

    /** A `git://` address on this listener. */
    public function gitUrl(string $path = '/repo.git'): string
    {
        return 'git://127.0.0.1:'.$this->port.$path;
    }

    /** The number of connections accepted since start. */
    public function accepted(): int
    {
        return substr_count((string) @file_get_contents($this->dir.'/accepted.log'), "accepted\n");
    }

    public function pid(): ?int
    {
        return $this->process?->pid();
    }

    public function stop(): void
    {
        $this->process?->stop();
        $this->process = null;
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }
}
