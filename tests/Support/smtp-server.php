<?php

// A mail server for EmailDeliveryTest. It listens on this computer only, keeps no email and sends nothing.
// php smtp-server.php <mode> <file that counts the emails>
[, $mode, $count] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message) or exit($message);
echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

while ($client = @stream_socket_accept($server, 20)) {
    if ($mode === 'silent') {
        sleep(5);

        continue;
    }
    fwrite($client, $mode === 'busy' ? "421 try later\r\n" : "220 test\r\n");
    while (($line = fgets($client)) !== false) {
        $command = strtoupper(substr($line, 0, 4));
        if ($command === 'DATA') {
            fwrite($client, "354 go on\r\n");
            while (($line = fgets($client)) !== false && rtrim($line) !== '.');
            file_put_contents($count, 'x', FILE_APPEND);
            if ($mode === 'lost-answer') {
                break;
            }
            if ($mode === 'slow-answer') {
                sleep(4);
                break;
            }
            if ($mode === 'full') {
                fwrite($client, "452 mailbox is full\r\n");

                continue;
            }
        }
        fwrite($client, $command === 'QUIT' ? "221 bye\r\n" : "250 ok\r\n");
    }
    fclose($client);
}
