<?php

namespace Tests\Support\ModelStandIn;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\RoleAssignment;
use ClarionApp\LlmClient\Models\Server;
use ClarionApp\LlmClient\Services\RoleAssignmentService;
use ClarionApp\LlmClient\ValueObjects\ModelRole;
use RuntimeException;

/**
 * A stand-in model server: a real `php -S` process on a free local port,
 * answering `POST /v1/chat/completions` in the OpenAI dialect.
 *
 * Every request is appended to a JSONL log on arrival (method, path, model,
 * whether tools were sent, the messages, the authorization and Host headers,
 * the body length and the start time), and its end time is appended when the
 * answer has been written, so two requests can be checked for overlap.
 *
 * The answers are a script: a list of answers built with the static
 * builders (ok, delay, status, empty, think, redirect, long, blocked). The
 * n-th request gets the n-th answer; once the script is used up the last
 * answer repeats. With no script every request gets ok(DEFAULT_TEXT).
 *
 * Registering the stand-in creates llm-client's own Server and LanguageModel
 * rows, so a request reaches it only through llm-client's real ask().
 */
final class ModelStandIn
{
    public const DEFAULT_TEXT = 'A stand-in description of the project.';

    public const TOKEN = 'sk-standin-SECRET-4242';

    /** @var resource|null */
    private $process = null;

    private ?int $pid = null;

    private int $port = 0;

    private string $dir;

    private ?Server $server = null;

    /** @var list<string> */
    private array $models = [];

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/portfolio-model-standin-'.bin2hex(random_bytes(6));
    }

    /**
     * Start the server. $workers > 1 lets it answer several requests at once
     * (PHP_CLI_SERVER_WORKERS); with one worker a slow or blocked answer
     * holds every later request to the same stand-in.
     */
    public static function start(int $workers = 1): self
    {
        return (new self())->boot($workers);
    }

    // ---- answers -------------------------------------------------------

    /** @return array<string, mixed> a 200 answer whose content is $text */
    public static function ok(string $text = self::DEFAULT_TEXT): array
    {
        return ['answer' => 'text', 'text' => $text];
    }

    /** @return array<string, mixed> ok($text) after waiting $seconds (the request is logged first) */
    public static function delay(float $seconds, string $text = self::DEFAULT_TEXT): array
    {
        return ['answer' => 'text', 'text' => $text, 'sleep' => $seconds];
    }

    /**
     * An HTTP error. In $body, `{authorization}` and `{host}` are replaced by
     * the authorization and Host headers the stand-in received, so a test
     * can prove neither travels any further than the HTTP client.
     *
     * @return array<string, mixed>
     */
    public static function status(int $code, string $body = 'rejected key {authorization} at host {host}'): array
    {
        return ['answer' => 'status', 'status' => $code, 'body' => $body];
    }

    /** @return array<string, mixed> a 200 answer with empty content */
    public static function empty(): array
    {
        return ['answer' => 'text', 'text' => ''];
    }

    /** @return array<string, mixed> a 200 answer whose content is only a reasoning block */
    public static function think(string $text): array
    {
        return ['answer' => 'text', 'text' => '<think>'.$text.'</think>'];
    }

    /** @return array<string, mixed> a redirect ($code 301/302/303/307/308) to $url */
    public static function redirect(int $code, string $url): array
    {
        return ['answer' => 'redirect', 'status' => $code, 'location' => $url];
    }

    /** @return array<string, mixed> a 200 answer of exactly $characters characters (multibyte words) */
    public static function long(int $characters): array
    {
        return ['answer' => 'long', 'length' => $characters];
    }

    /**
     * An answer held until the test calls release(): the request is logged,
     * then the router waits on a FIFO in the stand-in's directory and
     * answers with whatever text release() writes into it.
     *
     * @return array<string, mixed>
     */
    public static function blocked(): array
    {
        return ['answer' => 'blocked'];
    }

    /** Replace the script. The n-th request gets the n-th answer; the last one repeats. */
    public function script(array ...$answers): self
    {
        $this->writeJson('script.json', array_values($answers));
        @unlink($this->dir.'/counter');

        return $this;
    }

    /** Replace the script with one answer for every request. */
    public function answer(array $answer): self
    {
        return $this->script($answer);
    }

    /**
     * Let a blocked() answer go: wait (up to $seconds) until the blocked
     * request has arrived, then write $text into the FIFO it waits on.
     */
    public function release(string $text = self::DEFAULT_TEXT, float $seconds = 10.0): void
    {
        $fifo = $this->fifoPath();
        $deadline = microtime(true) + $seconds;
        while (!file_exists($this->dir.'/blocked.waiting') && microtime(true) < $deadline) {
            usleep(20000);
        }
        if (!file_exists($this->dir.'/blocked.waiting')) {
            throw new RuntimeException('no request is waiting on the stand-in\'s blocked answer');
        }

        // The reader has the FIFO open (or is opening it), so this open
        // does not wait for long.
        $handle = fopen($fifo, 'w');
        if ($handle === false) {
            throw new RuntimeException('the stand-in\'s FIFO could not be opened for writing');
        }
        fwrite($handle, $text);
        fclose($handle);
        @unlink($this->dir.'/blocked.waiting');
    }

    // ---- registration in llm-client ------------------------------------

    /**
     * Register this stand-in as an llm-client server (OpenAI-typed, token
     * TOKEN) with the given models. $url replaces the stand-in's own
     * address, e.g. closedPortUrl() or credentialedUrl().
     *
     * @param list<string> $models
     */
    public function register(string $name, array $models = ['stand-in-model'], ?string $url = null): Server
    {
        $this->server = Server::create([
            'name' => $name,
            'server_url' => $url ?? $this->url(),
            'token' => self::TOKEN,
            'provider_type' => ProviderType::OpenAI->value,
        ]);

        foreach ($models as $model) {
            LanguageModel::create(['name' => $model, 'server_id' => $this->server->id]);
        }
        $this->models = array_values($models);

        return $this->server;
    }

    /** The server register() created. */
    public function server(): Server
    {
        if ($this->server === null) {
            throw new RuntimeException('the stand-in has not been registered');
        }

        return $this->server;
    }

    /**
     * Make this registered stand-in the decoy: assign it (with its first
     * model) to every conversation role, both for $userId and for the
     * installation, through llm-client's RoleAssignmentService.
     */
    public function assignToEveryRole(string $userId): void
    {
        $roles = app(RoleAssignmentService::class);
        $model = $this->models[0] ?? 'stand-in-model';

        foreach ([ModelRole::Inference, ModelRole::Judge, ModelRole::Embedding] as $role) {
            foreach ([$userId, RoleAssignment::INSTALLATION_SCOPE_ID] as $owner) {
                $roles->set($role, $owner, (string) $this->server()->id, $model);
            }
        }
    }

    /** An address on a local port with nothing listening (at the moment of asking). */
    public static function closedPortUrl(): string
    {
        return 'http://127.0.0.1:'.self::freePort();
    }

    /** This stand-in's address with `user:secret@` credentials in it. */
    public function credentialedUrl(): string
    {
        return 'http://user:secret@127.0.0.1:'.$this->port;
    }

    // ---- the server ----------------------------------------------------

    /** The server address, without any path: `http://127.0.0.1:{port}`. */
    public function url(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    /** `127.0.0.1:{port}`, the form a leaked address would take in a sentence. */
    public function hostPort(): string
    {
        return '127.0.0.1:'.$this->port;
    }

    public function pid(): ?int
    {
        return $this->pid;
    }

    /**
     * Every request received so far, oldest first. Each row: id, method,
     * path, model, has_tools, stream, messages, authorization, host,
     * body_length, started_at, ended_at (null while unanswered).
     *
     * @return list<array<string, mixed>>
     */
    public function requests(): array
    {
        $path = $this->dir.'/requests.jsonl';
        if (!is_file($path)) {
            return [];
        }

        $rows = [];
        $ends = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            if (($row['event'] ?? null) === 'end') {
                $ends[$row['id']] = $row['ended_at'];
                continue;
            }
            $rows[] = $row;
        }

        return array_map(static function (array $row) use ($ends): array {
            unset($row['event']);
            $row['ended_at'] = $ends[$row['id']] ?? null;

            return $row;
        }, $rows);
    }

    /** Stop the server and remove its working files. Safe to call twice. */
    public function stop(): void
    {
        $this->kill();

        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    private function boot(int $workers): self
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        file_put_contents($this->dir.'/requests.jsonl', '');
        if (!file_exists($this->fifoPath()) && !posix_mkfifo($this->fifoPath(), 0600)) {
            throw new RuntimeException('the stand-in\'s FIFO could not be created');
        }
        $this->script();

        $env = getenv();
        unset($env['PHP_CLI_SERVER_WORKERS']);
        if ($workers > 1) {
            $env['PHP_CLI_SERVER_WORKERS'] = (string) $workers;
        }
        $env['MODEL_STANDIN_DIR'] = $this->dir;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->port = self::freePort();
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:'.$this->port, __DIR__.'/router.php'],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', $this->dir.'/server.out', 'a'],
                    2 => ['file', $this->dir.'/server.out', 'a'],
                ],
                $pipes,
                $this->dir,
                $env,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('the stand-in model server could not be started');
            }
            $this->process = $process;
            $this->pid = (int) proc_get_status($process)['pid'];

            if ($this->waitUntilAnswering(10.0)) {
                $stand = $this;
                register_shutdown_function(static function () use ($stand): void {
                    $stand->stop();
                });

                return $this;
            }

            // The port was taken between asking and binding: try another.
            $this->kill();
        }

        throw new RuntimeException('the stand-in model server did not start: '.@file_get_contents($this->dir.'/server.out'));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("no free port: {$error}");
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function fifoPath(): string
    {
        return $this->dir.'/release.fifo';
    }

    private function writeJson(string $file, array $value): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        file_put_contents($this->dir.'/'.$file, json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    private function kill(): void
    {
        if ($this->process === null) {
            return;
        }

        $process = $this->process;
        $pid = $this->pid;
        $this->process = null;
        $this->pid = null;

        // A router blocked on the FIFO is let go first ('r+' never waits
        // for a reader), so the process can end on SIGTERM.
        if (file_exists($this->dir.'/blocked.waiting')) {
            $handle = @fopen($this->fifoPath(), 'r+');
            if ($handle !== false) {
                fclose($handle);
            }
        }

        if (proc_get_status($process)['running']) {
            // With workers, php -S forks children: end them too.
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

        // proc_close() has reaped the child; wait for its socket to close too.
        if ($pid !== null) {
            $deadline = microtime(true) + 2.0;
            while (is_dir('/proc/'.$pid) && microtime(true) < $deadline) {
                usleep(20000);
            }
        }
    }

    /** @return list<int> the direct children of $pid */
    private static function childrenOf(int $pid): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
            $fields = @file_get_contents($stat);
            if ($fields === false) {
                continue;
            }
            // pid (comm) state ppid ...: comm may contain spaces, so read after the last ')'.
            $rest = explode(' ', trim(substr($fields, strrpos($fields, ')') + 2)));
            if ((int) ($rest[1] ?? 0) === $pid) {
                $children[] = (int) basename(dirname($stat));
            }
        }

        return $children;
    }

    private function waitUntilAnswering(float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($this->process === null || !proc_get_status($this->process)['running']) {
                return false;
            }
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return true;
            }
            usleep(50000);
        }

        return false;
    }
}
