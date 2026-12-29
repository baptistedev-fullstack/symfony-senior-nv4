<?php

// Un envoi du formulaire, comme le ferait une requête.

use App\Kernel;
use App\Tests\Support\Ports;

require dirname(__DIR__, 2).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$ports = $kernel->getContainer()->get('test.service_container')->get(Ports::class);

echo ($ports->placeOrder)($_SERVER['argv'][1], ['TASSE' => 1], 'lea@exemple.fr')->reference;
