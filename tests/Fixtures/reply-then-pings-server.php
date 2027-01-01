<?php

declare(strict_types=1);

// Local only. Answers each request with the text in first.txt, then with
// comments for some seconds or until the client has gone.
$folder = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($folder.'/ready.part', 'http://'.stream_socket_get_name($server, false).'/');
rename($folder.'/ready.part', $folder.'/ready.txt');
$until = microtime(true) + 15;

while (microtime(true) < $until) {
    $connection = @stream_socket_accept($server, 1);

    if ($connection === false) {
        continue;
    }

    stream_set_timeout($connection, 2);
    $head = '';
    while (! str_ends_with($head, "\r\n\r\n") && ! feof($connection)) {
        $head .= fgets($connection);
    }
    $left = preg_match('/^content-length: (\d+)/mi', $head, $found) === 1 ? (int) $found[1] : 0;
    while ($left > 0 && ! feof($connection)) {
        $left -= strlen((string) fread($connection, $left));
    }

    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n".file_get_contents($folder.'/first.txt'));
    for ($ping = 0; $ping < 20; $ping++) {
        usleep(150_000);
        if (@fwrite($connection, ": ping\n\n") === false) {
            break;
        }
    }
    fclose($connection);
}
