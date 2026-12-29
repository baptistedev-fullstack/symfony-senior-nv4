<?php

// Une fausse banque sur un vrai port : elle note chaque demande, puis répond ce que le test demande, dans l'ordre.
// « ok » accepte, « slow » aussi mais après trois secondes, « cut » coupe sans répondre, « hold » ne répond jamais,
// « 302 » redirige vers /ailleurs.

/** @var list<string> $argv */
$argv = $_SERVER['argv'];
[, $port, $log] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:'.$port);
if (false === $server) {
    exit(1);
}
echo "prête\n";

foreach (array_slice($argv, 3) as $answer) {
    $connection = stream_socket_accept($server, 60);
    if (false === $connection) {
        exit(1);
    }
    $request = trim((string) fgets($connection));
    $headers = [];
    while ('' !== $line = trim((string) fgets($connection))) {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $length = (int) ($headers['content-length'] ?? 0);
    $body = $length > 0 ? stream_get_contents($connection, $length) : '';
    file_put_contents($log, json_encode(['request' => $request, 'key' => $headers['idempotency-key'] ?? null, 'body' => $body])."\n", \FILE_APPEND);

    if ('hold' === $answer) {
        $held[] = $connection;
        continue;
    }
    if ('slow' === $answer) {
        sleep(3);
    }
    if ('cut' !== $answer) {
        $json = '{"id":"banque-1","url":"http://127.0.0.1:8085/payer/banque-1"}';
        $status = '302' === $answer ? "302 Found\r\nLocation: http://127.0.0.1:$port/ailleurs" : '201 Created';
        @fwrite($connection, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: ".strlen($json)."\r\nConnection: close\r\n\r\n$json");
    }
    fclose($connection);
}
