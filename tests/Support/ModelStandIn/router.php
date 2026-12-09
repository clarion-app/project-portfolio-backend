<?php

/*
 * Router of the stand-in model server, run under `php -S` by
 * Tests\Support\ModelStandIn\ModelStandIn.
 *
 * Every request is appended to the JSONL log on arrival, before any wait, so
 * a caller that gives up on a slow answer still leaves its request on record.
 * Its end time is appended once the answer is written. The answer is the
 * next one of the script the control class writes (the last one repeats).
 */

$dir = (string) getenv('MODEL_STANDIN_DIR');
$logPath = $dir.'/requests.jsonl';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];

$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}

$id = bin2hex(random_bytes(8));
$log = static function (array $entry) use ($logPath): void {
    file_put_contents($logPath, json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
};

$log([
    'id' => $id,
    'method' => $method,
    'path' => $path,
    'model' => $body['model'] ?? null,
    'has_tools' => array_key_exists('tools', $body),
    'stream' => $body['stream'] ?? null,
    'messages' => $body['messages'] ?? null,
    'authorization' => $headers['authorization'] ?? null,
    'host' => $headers['host'] ?? null,
    'body_length' => strlen($raw),
    'started_at' => microtime(true),
]);

register_shutdown_function(static function () use ($log, $id): void {
    $log(['id' => $id, 'event' => 'end', 'ended_at' => microtime(true)]);
});

$respond = static function (int $status, array|string $payload, string $type = 'application/json'): void {
    http_response_code($status);
    header('Content-Type: '.$type);
    echo is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    $respond(405, ['error' => ['message' => 'method not allowed']]);

    return true;
}

if ($path !== '/v1/chat/completions') {
    $respond(404, ['error' => ['message' => 'not found']]);

    return true;
}

// The next answer of the script: a counter under an exclusive lock, so
// concurrent workers take consecutive answers.
$script = json_decode((string) @file_get_contents($dir.'/script.json'), true);
$script = is_array($script) ? array_values($script) : [];
$counter = fopen($dir.'/counter', 'c+');
flock($counter, LOCK_EX);
$n = (int) stream_get_contents($counter);
ftruncate($counter, 0);
rewind($counter);
fwrite($counter, (string) ($n + 1));
fflush($counter);
flock($counter, LOCK_UN);
fclose($counter);

$answer = $script === [] ? ['answer' => 'text', 'text' => 'A stand-in description of the project.'] : $script[min($n, count($script) - 1)];

$sleep = (float) ($answer['sleep'] ?? 0);
if ($sleep > 0) {
    usleep((int) round($sleep * 1000000));
}

$textAnswer = static function (string $text) use ($body): array {
    return [
        'id' => 'chatcmpl-standin',
        'object' => 'chat.completion',
        'model' => $body['model'] ?? 'stand-in-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $text],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150],
    ];
};

switch ($answer['answer'] ?? 'text') {
    case 'text':
        $respond(200, $textAnswer((string) ($answer['text'] ?? '')));
        break;

    case 'long':
        $length = max(0, (int) ($answer['length'] ?? 0));
        $unit = 'Ünïcödé wörds ';
        $text = mb_substr(str_repeat($unit, intdiv($length, mb_strlen($unit)) + 1), 0, $length);
        $respond(200, $textAnswer($text));
        break;

    case 'status':
        $text = strtr((string) ($answer['body'] ?? ''), [
            '{authorization}' => (string) ($headers['authorization'] ?? ''),
            '{host}' => (string) ($headers['host'] ?? ''),
        ]);
        $respond((int) ($answer['status'] ?? 500), ['error' => ['type' => 'standin_error', 'message' => $text]]);
        break;

    case 'redirect':
        http_response_code((int) ($answer['status'] ?? 302));
        header('Location: '.(string) ($answer['location'] ?? '/'));
        break;

    case 'blocked':
        // Wait until the test writes the answer into the FIFO (release()).
        touch($dir.'/blocked.waiting');
        $fifo = fopen($dir.'/release.fifo', 'r');
        $text = $fifo === false ? '' : (string) stream_get_contents($fifo);
        if ($fifo !== false) {
            fclose($fifo);
        }
        $respond(200, $textAnswer($text));
        break;

    default:
        $respond(500, ['error' => ['message' => 'unknown stand-in answer']]);
}

return true;
