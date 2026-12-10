<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A real http server on 127.0.0.1 (`php -S` with PullStandIns/router.php)
 * that a pull, or a plain git control, talks to over the real protocol.
 * Each instance answers in one way:
 *
 * - unauthorized(): 401 with `WWW-Authenticate: Basic`, so git asks for
 *   credentials;
 * - slow($seconds): accepts and answers nothing for $seconds;
 * - smartHttp($bareRepo): git's smart http through the real
 *   `git http-backend`, a success path over http;
 * - proxy(): a forward proxy that forwards nothing (absolute-form requests;
 *   `php -S` drops `CONNECT`, so only http remotes go through it): 401 for
 *   a request without credentials, then 502;
 * - bundle(): 404 for everything (a bundle address).
 *
 * Every request is logged as its request line and the names of the headers
 * it carried (whether a credential, a cookie or an extra header arrived),
 * never their values. stop() ends the process and removes the files.
 */
final class HttpStandIn
{
    private string $dir;

    private int $port = 0;

    private ?StandInProcess $process = null;

    private function __construct(array $mode)
    {
        $this->dir = sys_get_temp_dir().'/pp-http-standin-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir.'/mode.json', json_encode($mode, JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/requests.log', '');
        $this->boot();
    }

    public static function unauthorized(): self
    {
        return new self(['mode' => 'unauthorized']);
    }

    /** 403 for every request. */
    public static function forbidden(): self
    {
        return new self(['mode' => 'forbidden']);
    }

    public static function slow(int $seconds): self
    {
        return new self(['mode' => 'slow', 'seconds' => $seconds]);
    }

    /**
     * Serve $bareRepo (a bare repository) at url(). With $requireAuth a
     * request without an `Authorization` header is answered 401 with
     * `WWW-Authenticate: Basic` first (any credential is then accepted).
     */
    public static function smartHttp(string $bareRepo, bool $requireAuth = false): self
    {
        return new self(['mode' => 'smart', 'repo' => rtrim($bareRepo, '/'), 'auth' => $requireAuth]);
    }

    public static function proxy(): self
    {
        return new self(['mode' => 'proxy']);
    }

    public static function bundle(): self
    {
        return new self(['mode' => 'bundle']);
    }

    /**
     * The repository address: for smartHttp() the served repository's
     * address, for the others an address on this server.
     */
    public function url(string $path = '/repo.git'): string
    {
        $mode = json_decode((string) file_get_contents($this->dir.'/mode.json'), true);
        if (($mode['mode'] ?? '') === 'smart') {
            $path = '/'.basename((string) $mode['repo']);
        }

        return 'http://127.0.0.1:'.$this->port.$path;
    }

    /** `http://127.0.0.1:<port>`, the form for a proxy setting. */
    public function base(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    public function port(): int
    {
        return $this->port;
    }

    /** `127.0.0.1:<port>`, the form a leaked address would take in a text. */
    public function hostPort(): string
    {
        return '127.0.0.1:'.$this->port;
    }

    /** @return list<string> one line per request: "<METHOD> <URI> | headers: <names>" */
    public function requests(): array
    {
        return array_values(array_filter(
            explode("\n", (string) @file_get_contents($this->dir.'/requests.log')),
            static fn (string $line): bool => $line !== '',
        ));
    }

    /** Whether any logged request carried a header named $name (case-insensitive). */
    public function sawHeader(string $name): bool
    {
        foreach ($this->requests() as $line) {
            $names = explode(',', (string) substr($line, (int) strpos($line, '| headers: ') + 11));
            foreach ($names as $seen) {
                if (strcasecmp(trim($seen), $name) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    public function pid(): ?int
    {
        return $this->process?->pid();
    }

    /** Stop the server and remove its files. Safe to call twice. */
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

    private function boot(): void
    {
        $env = getenv();
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $env['PULL_HTTP_STANDIN_DIR'] = $this->dir;
        // Two workers, so a slow request does not hold every other one.
        $env['PHP_CLI_SERVER_WORKERS'] = '2';

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->port = StandInProcess::freePort();
            $this->process = StandInProcess::start(
                [PHP_BINARY, '-S', '127.0.0.1:'.$this->port, __DIR__.'/PullStandIns/router.php'],
                $this->dir,
                $this->dir.'/server.out',
                $env,
            );
            if ($this->process->waitUntilListening($this->port)) {
                // The readiness probe is not a request; start with an empty log.
                file_put_contents($this->dir.'/requests.log', '');
                $stand = $this;
                register_shutdown_function(static function () use ($stand): void {
                    $stand->stop();
                });

                return;
            }
            $this->process->stop();
        }

        throw new RuntimeException('the http stand-in did not start: '.@file_get_contents($this->dir.'/server.out'));
    }
}
