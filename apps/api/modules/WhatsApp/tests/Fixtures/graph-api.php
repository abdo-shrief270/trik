<?php

declare(strict_types=1);

/*
 * Plays WhatsApp's send endpoint on this machine for tests that need real connections, many at once (GraphApi starts it):
 *   php graph-api.php <file with the plan> <file for what was asked>
 * It keeps connections open (HTTP/1.1), answers each message after `ms`, and says on its first line where it listens. The plan is read
 * again for each message: {"ms": 150, "all": <do>, "to": {"<phone>": [<do the first time>, <the second>]}}, where <do> is
 * {"status": 429, "body": "…" (or "base64": for what isn't text), "headers": "Retry-After: 2\r\n", "ms": 20, "do": "hang" (no answer) | "close" (the connection ends) | "cut" (in the middle of the answer)}.
 */

[, $plan, $asked] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 511]]));
echo stream_socket_get_name($server, false), "\n";
$open = $read = $answers = $times = $kept = [];

while (true) {
    $ready = [$server, ...$open];
    $none = null;
    $wait = $answers === [] ? 1.0 : max(0.0, min(array_column($answers, 'at')) - microtime(true));
    @stream_select($ready, $none, $none, (int) $wait, (int) (fmod($wait, 1) * 1e6));

    foreach ($ready as $socket) {
        if ($socket === $server) {
            if (($new = @stream_socket_accept($server, 0)) !== false) {
                stream_set_blocking($new, false);
                [$open[(int) $new], $read[(int) $new], $kept[(int) $new]] = [$new, '', 0];
            }

            continue;
        }
        $id = (int) $socket;
        $some = @fread($socket, 65536);
        if ($some === '' || $some === false) {
            fclose($socket);
            unset($open[$id], $read[$id], $answers[$id]);

            continue;
        }
        $read[$id] .= $some;
        $body = strpos($read[$id], "\r\n\r\n");
        if ($body === false || preg_match('/content-length: (\d+)/i', $read[$id], $length) !== 1 || strlen($read[$id]) < $body + 4 + (int) $length[1]) {
            continue;
        }
        $message = json_decode(substr($read[$id], $body + 4), true);
        $to = $message['to'];
        $times[$to] = ($times[$to] ?? 0) + 1;
        $says = json_decode((string) file_get_contents($plan), true);
        $do = $says['to'][$to][$times[$to] - 1] ?? $says['all'] ?? [];
        file_put_contents($asked, json_encode(['at' => microtime(true), 'to' => $to, 'open' => count($answers) + 1, 'kept' => $kept[$id]++, 'head' => substr($read[$id], 0, $body), 'tag' => $message['biz_opaque_callback_data'] ?? null])."\n", FILE_APPEND);
        $read[$id] = '';
        if (($do['do'] ?? '') === 'close') {
            fclose($socket);
            unset($open[$id], $read[$id]);

            continue;
        }
        $text = $do['body'] ?? (isset($do['base64']) ? base64_decode($do['base64']) : null) ?? json_encode(['messages' => [['id' => 'wamid.'.$to]]]);
        $answers[$id] = [
            'at' => ($do['do'] ?? '') === 'hang' ? INF : microtime(true) + ($do['ms'] ?? $says['ms'] ?? 0) / 1000,
            'text' => 'HTTP/1.1 '.($do['status'] ?? 200)." Said\r\nContent-Type: application/json\r\n".($do['headers'] ?? '').'Content-Length: '.(strlen($text) + (($do['do'] ?? '') === 'cut' ? 10 : 0))."\r\n\r\n{$text}",
            'cut' => ($do['do'] ?? '') === 'cut',
        ];
    }
    foreach ($answers as $id => $answer) {
        if ($answer['at'] <= microtime(true)) {
            unset($answers[$id]);
            @fwrite($open[$id], $answer['text']);
            if ($answer['cut']) {
                fclose($open[$id]);
                unset($open[$id], $read[$id]);
            }
        }
    }
}
