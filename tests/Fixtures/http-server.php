<?php

declare(strict_types=1);

/**
 * Tiny HTTP server for `CurlHttpClientTest`: prints its port, then answers
 * one request after another according to the path. Never listens outside
 * 127.0.0.1; stopped by the test, or by itself after 30 s.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false), "\n";

$silent = [];
$end = time() + 30;
while (time() < $end) {
    $client = @stream_socket_accept($server, 1);
    if ($client === false) {
        continue;
    }

    $request = '';
    while (!str_contains($request, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $request .= $line;
    }
    $path = explode(' ', $request)[1] ?? '/';

    if ($path === '/silent') {
        $silent[] = $client;
        continue;
    }

    fwrite($client, match ($path) {
        '/cut'   => "HTTP/1.1 200 OK\r\nContent-Length: 1000\r\nConnection: close\r\n\r\npartial",
        '/error' => "HTTP/1.1 500 Oops\r\nContent-Length: 4\r\nConnection: close\r\n\r\noops",
        default  => "HTTP/1.1 200 OK\r\nX-Path: $path\r\nContent-Length: " . strlen($path)
            . "\r\nConnection: close\r\n\r\n$path",
    });
    fclose($client);
}
