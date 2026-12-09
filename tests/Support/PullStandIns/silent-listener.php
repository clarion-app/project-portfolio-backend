<?php

/*
 * SilentListener's process: listen on 127.0.0.1:<port> (argv[1]), accept
 * every connection and never answer, until killed. Each accepted
 * connection is logged to the file named in argv[2].
 */

$port = (int) ($argv[1] ?? 0);
$log = (string) ($argv[2] ?? '/dev/null');

$server = stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $error);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$error}\n");
    exit(1);
}

$held = [];
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client !== false) {
        $held[] = $client;
        file_put_contents($log, "accepted\n", FILE_APPEND | LOCK_EX);
    }
}
