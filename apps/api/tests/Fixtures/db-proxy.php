<?php

declare(strict_types=1);

/*
 * Stands between one connection or process and a server (PostgreSQL, Redis), so that a test can take the server away from it only:
 * php db-proxy.php <host:port of the server> [port to listen on].
 * It says its address on its first line. Killed, every connection through it ends at once, and new ones are refused until it is started again.
 */

$server = stream_socket_server('tcp://127.0.0.1:'.($argv[2] ?? '0'), $code, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['so_reuseaddr' => true]]));
echo stream_socket_get_name($server, false), "\n";
$open = $other = [];

while (true) {
    $ready = [$server, ...$open];
    $none = null;
    @stream_select($ready, $none, $none, 1);
    foreach ($ready as $socket) {
        if ($socket === $server) {
            $in = @stream_socket_accept($server, 0);
            $out = $in === false ? false : @stream_socket_client('tcp://'.$argv[1]);
            if ($in !== false && $out !== false) {
                [$open[(int) $in], $open[(int) $out], $other[(int) $in], $other[(int) $out]] = [$in, $out, $out, $in];
            }

            continue;
        }
        if (! isset($open[(int) $socket])) {
            continue; // closed with its other end just now
        }
        $some = @fread($socket, 65536);
        if ($some !== '' && $some !== false) {
            fwrite($other[(int) $socket], $some);

            continue;
        }
        foreach ([$other[(int) $socket], $socket] as $end) {
            unset($open[(int) $end], $other[(int) $end]);
            fclose($end);
        }
    }
}
