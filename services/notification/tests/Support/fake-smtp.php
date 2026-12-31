<?php

// Un serveur de mail pour les essais : php fake-smtp.php PORT JOURNAL COMPORTEMENT…
//
// Un comportement par email reçu, le dernier valant pour les suivants :
//   ok     il prend l'email ;
//   slow   il le prend, mais ne répond qu'après une seconde ;
//   refuse il refuse le destinataire, en citant son adresse ;
//   hang   il reçoit tout l'email, puis ne répond plus ;
//   cut    il reçoit tout l'email, puis raccroche sans répondre.
// Chaque email reçu en entier est noté dans le journal, une ligne JSON avec ses destinataires et son texte.

[, $port, $log] = $_SERVER['argv'];
$behaviours = array_slice($_SERVER['argv'], 3);
$server = stream_socket_server("tcp://127.0.0.1:$port", $code, $error);
if (false === $server) {
    fwrite(\STDERR, (string) $error);
    exit(1);
}
$count = tempnam(sys_get_temp_dir(), 'smtp');
file_put_contents($count, '0');
pcntl_signal(\SIGCHLD, \SIG_IGN);
echo "prêt\n";

// Le numéro de l'email, partagé entre les connexions.
$next = static function () use ($count): int {
    $file = fopen($count, 'r+') ?: throw new RuntimeException('Compteur illisible.');
    flock($file, \LOCK_EX);
    $number = (int) fread($file, 20);
    ftruncate($file, 0);
    rewind($file);
    fwrite($file, (string) ($number + 1));
    fclose($file);

    return $number;
};

while (true) {
    $client = @stream_socket_accept($server, 60);
    if (false === $client) {
        break;
    }
    // Une connexion reste ouverte entre deux emails : chacune a son processus.
    if (0 !== pcntl_fork()) {
        fclose($client);
        continue;
    }
    // Sinon ce processus garderait le port après l'arrêt du serveur.
    fclose($server);
    fwrite($client, "220 faux serveur\r\n");
    $recipients = [];
    while (false !== $line = fgets($client)) {
        $verb = strtoupper(substr($line, 0, 4));
        if ('RCPT' === $verb) {
            $address = preg_match('/<([^>]*)>/', $line, $found) ? $found[1] : '';
            if ('refuse' === ($behaviours[min((int) file_get_contents($count), count($behaviours) - 1)] ?? 'ok')) {
                $next();
                fwrite($client, "550 5.1.1 <$address>: Recipient address rejected: $address unknown\r\n");
                continue;
            }
            $recipients[] = $address;
        }
        if ('DATA' !== $verb) {
            fwrite($client, 'QUIT' === $verb ? "221 au revoir\r\n" : "250 ok\r\n");
            if ('QUIT' === $verb) {
                break;
            }
            if ('RSET' === $verb) {
                $recipients = [];
            }
            continue;
        }
        fwrite($client, "354 envoyez\r\n");
        for ($data = ''; false !== ($line = fgets($client)) && ".\r\n" !== $line; $data .= $line) {
        }
        $behaviour = $behaviours[min($next(), count($behaviours) - 1)] ?? 'ok';
        file_put_contents($log, json_encode(['to' => $recipients, 'data' => $data])."\n", \FILE_APPEND | \LOCK_EX);
        $recipients = [];
        if ('hang' === $behaviour) {
            sleep(60);
        }
        if ('cut' === $behaviour || 'hang' === $behaviour) {
            break;
        }
        if ('slow' === $behaviour) {
            sleep(1);
        }
        fwrite($client, "250 reçu\r\n");
    }
    exit(0);
}
