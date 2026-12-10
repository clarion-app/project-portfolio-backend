<?php

/*
 * The `php -S` router of HttpStandIn. Its working files are in the
 * directory named by PULL_HTTP_STANDIN_DIR: `mode.json` says how to answer,
 * and every request is logged to `requests.log` as one line: the request
 * line, then the names (never the values) of the headers it carried.
 *
 * Modes:
 * - unauthorized: 401 with `WWW-Authenticate: Basic`;
 * - forbidden: 403 for everything (a server that refuses the account);
 * - slow: sleep the given seconds, then 503;
 * - smart: git's smart http through the real `git http-backend` (CGI) for
 *   the bare repository named in mode.json; with `auth` set, a request
 *   without an `Authorization` header is answered 401 first;
 * - proxy: a forward proxy that forwards nothing: a request without an
 *   `Authorization` header is answered 401 with `WWW-Authenticate: Basic`
 *   (so a client fills its credentials and sends them again through this
 *   proxy), every other request 502;
 * - bundle: 404 for everything.
 */

$dir = (string) getenv('PULL_HTTP_STANDIN_DIR');
$mode = json_decode((string) @file_get_contents($dir.'/mode.json'), true) ?: ['mode' => 'bundle'];

$headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
$line = ($_SERVER['REQUEST_METHOD'] ?? '?').' '.($_SERVER['REQUEST_URI'] ?? '?')
    .' | headers: '.implode(',', array_keys($headers))."\n";
file_put_contents($dir.'/requests.log', $line, FILE_APPEND | LOCK_EX);

$has = static function (string $name) use ($headers): bool {
    foreach (array_keys($headers) as $key) {
        if (strcasecmp((string) $key, $name) === 0) {
            return true;
        }
    }

    return false;
};
$header = static function (string $name) use ($headers): ?string {
    foreach ($headers as $key => $value) {
        if (strcasecmp((string) $key, $name) === 0) {
            return (string) $value;
        }
    }

    return null;
};

switch ($mode['mode']) {
    case 'unauthorized':
        http_response_code(401);
        header('WWW-Authenticate: Basic realm="stand-in"');
        echo "unauthorized\n";
        break;

    case 'forbidden':
        http_response_code(403);
        echo "forbidden\n";
        break;

    case 'slow':
        sleep((int) ($mode['seconds'] ?? 30));
        http_response_code(503);
        echo "slow\n";
        break;

    case 'proxy':
        if (!$has('Authorization') && !$has('Proxy-Authorization')) {
            http_response_code(401);
            header('WWW-Authenticate: Basic realm="stand-in"');
            echo "unauthorized\n";
            break;
        }
        http_response_code(502);
        echo "bad gateway\n";
        break;

    case 'smart':
        if (!empty($mode['auth']) && !$has('Authorization')) {
            http_response_code(401);
            header('WWW-Authenticate: Basic realm="stand-in"');
            echo "unauthorized\n";
            break;
        }
        $repo = (string) $mode['repo'];
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');
        $env = [
            'PATH'                => (string) getenv('PATH'),
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_PROJECT_ROOT'    => dirname($repo),
            'GIT_HTTP_EXPORT_ALL' => '1',
            'PATH_INFO'           => $path,
            'REQUEST_METHOD'      => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'QUERY_STRING'        => $query,
            'CONTENT_TYPE'        => (string) ($header('Content-Type') ?? ''),
            'REMOTE_ADDR'         => '127.0.0.1',
        ];
        if (($encoding = $header('Content-Encoding')) !== null) {
            $env['HTTP_CONTENT_ENCODING'] = $encoding;
        }
        if (($protocol = $header('Git-Protocol')) !== null) {
            $env['GIT_PROTOCOL'] = $protocol;
        }
        $input = (string) file_get_contents('php://input');
        $env['CONTENT_LENGTH'] = (string) strlen($input);

        $process = proc_open(['git', 'http-backend'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir.'/backend.err', 'a']], $pipes, dirname($repo), $env);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $split = strpos($output, "\r\n\r\n");
        $sep = 4;
        if ($split === false) {
            $split = strpos($output, "\n\n");
            $sep = 2;
        }
        $head = $split === false ? $output : substr($output, 0, $split);
        $body = $split === false ? '' : substr($output, $split + $sep);
        foreach (preg_split('/\r?\n/', $head) ?: [] as $cgiHeader) {
            if ($cgiHeader === '') {
                continue;
            }
            if (stripos($cgiHeader, 'Status:') === 0) {
                http_response_code((int) trim(substr($cgiHeader, 7)));
                continue;
            }
            header($cgiHeader);
        }
        echo $body;
        break;

    default:
        http_response_code(404);
        echo "not found\n";
}

return true;
