<?php

declare(strict_types=1);

/**
 * TronAPI 6.0
 *
 * Copyright (c) 2018-2026 iEXBase.
 *
 * @author  Shamsudin Serderov <steein.shamsudin@gmail.com>
 * @license https://github.com/iexexchanger/tron-api-php/blob/6.x/LICENSE MIT License
 * @link    https://github.com/iexexchanger/tron-api-php
 */

// Serve a single HTTP response on a kernel-assigned loopback port for the Guzzle integration test.
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false || ($address = stream_socket_get_name($server, false)) === false) {
    throw new RuntimeException('Could not bind the test HTTP server.');
}
echo $address . PHP_EOL;
fflush(STDOUT);
$connection = stream_socket_accept($server, 5);
fclose($server);
if ($connection === false) {
    throw new RuntimeException('No request reached the test HTTP server.');
}
stream_set_timeout($connection, 5);
while (($line = fgets($connection)) !== false && $line !== "\r\n") {
    // The request is a GET. Only its headers precede the response.
}
fwrite($connection, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
foreach (['{"data":"', str_repeat('a', 8_192), str_repeat('b', 8_192), '"}'] as $chunk) {
    fwrite($connection, dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n");
}
fflush($connection);
if (($argv[1] ?? 'complete') === 'complete') {
    // Deliver the terminal chunk separately from the final payload bytes.
    usleep(50_000);
    fwrite($connection, "0\r\n\r\n");
}
fclose($connection);
