<?php

declare(strict_types=1);

// One synthetic streamed HTTP response on a loopback port, for the stream
// deadline tests against the real HTTP handler. No provider, account or
// external address. Modes:
//   stall   - headers and one line, then silence;
//   trickle - a keep-alive comment line every 50 ms.
// Either way it gives up after 20 seconds, so it never outlives a test run.
$folder = $argv[1] ?? '';
$mode = $argv[2] ?? '';
if (! is_dir($folder) || dirname((string) realpath($folder)) !== realpath(sys_get_temp_dir()) || ! str_starts_with(basename($folder), 'prism-deadline-') || ! in_array($mode, ['stall', 'trickle'], true)) {
    exit(2);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    exit(3);
}
file_put_contents($folder.'/ready.tmp', json_encode(['url' => 'http://'.stream_socket_get_name($server, false).'/stream'], JSON_THROW_ON_ERROR));
rename($folder.'/ready.tmp', $folder.'/ready.json');

$connection = stream_socket_accept($server, 10);
if ($connection === false) {
    exit(4);
}
stream_set_timeout($connection, 10);
$headers = '';
while (! str_ends_with($headers, "\r\n\r\n") && strlen($headers) < 8192 && ! feof($connection)) {
    $headers .= fread($connection, 1);
}

$giveUpAt = microtime(true) + 20;
$write = static fn (string $bytes): bool => @fwrite($connection, $bytes) === strlen($bytes);

$write("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");

if ($mode === 'stall') {
    $write(": hello\n");
    while (microtime(true) < $giveUpAt) {
        usleep(100_000);
    }
} else {
    while (microtime(true) < $giveUpAt && $write(": ping\n")) {
        usleep(50_000);
    }
}

fclose($connection);
fclose($server);
