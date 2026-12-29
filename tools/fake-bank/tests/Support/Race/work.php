<?php

// Une requête, dans son propre processus et avec sa propre connexion.

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
[$path, $fields, $server, $content] = json_decode($_SERVER['argv'][1], true, flags: \JSON_THROW_ON_ERROR);
$request = Request::create('http://localhost'.$path, 'POST', $fields, server: $server, content: $content);
echo "prêt\n";
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => (string) $response->getContent()], \JSON_THROW_ON_ERROR);
