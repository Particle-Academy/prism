<?php

declare(strict_types=1);

// Two servers on one port, at 127.0.0.2 and 127.0.0.1. Prints the port, answers
// one request and says in the body which address it came to.
$checked = stream_socket_server('tcp://127.0.0.2:0');
$port = explode(':', (string) stream_socket_get_name($checked, false))[1];
$resolved = stream_socket_server("tcp://127.0.0.1:{$port}");
echo $port, PHP_EOL;
$servers = [$checked, $resolved];
$write = $except = null;
stream_select($servers, $write, $except, 10);
$client = stream_socket_accept(reset($servers));
fread($client, 8192);
fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n".explode(':', (string) stream_socket_get_name($client, false))[0]);
