<?php

// Un faux Paiement : il note chaque webhook reçu, puis répond ce que le test demande, dans l'ordre.
// Réponses : un code HTTP, « cut » (connexion coupée sans réponse), « hold » (connexion gardée sans réponse) ou
// « drip » (une erreur dont le détail arrive octet par octet, sans jamais se taire assez pour le délai d'inactivité).

/** @var list<string> $argv */
$argv = $_SERVER['argv'];
[, $port, $log] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:'.$port);
if (false === $server) {
    exit(1);
}
echo "prêt\n";

foreach (array_slice($argv, 3) as $answer) {
    $connection = stream_socket_accept($server, 30);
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
    file_put_contents($log, json_encode(['request' => $request, 'headers' => $headers, 'body' => $body])."\n", \FILE_APPEND);

    if ('hold' === $answer) {
        $held[] = $connection;
        continue;
    }
    if ('drip' === $answer) {
        @fwrite($connection, "HTTP/1.1 503 Essai\r\nContent-Type: application/problem+json\r\nContent-Length: 20\r\nConnection: close\r\n\r\n");
        foreach (str_split(str_repeat(' ', 20)) as $byte) {
            // La banque finit par couper la connexion.
            if (false === @fwrite($connection, $byte)) {
                break;
            }
            sleep(1);
        }
    } elseif ('cut' !== $answer) {
        @fwrite($connection, "HTTP/1.1 $answer Essai\r\nContent-Length: 0\r\nConnection: close\r\n".('302' === $answer ? "Location: /ailleurs\r\n" : '')."\r\n");
    }
    fclose($connection);
}
