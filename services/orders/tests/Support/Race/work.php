<?php

// Un envoi de formulaire, comme le ferait une requête.

use App\Kernel;
use App\Tests\Support\Ports;

require dirname(__DIR__, 2).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$ports = $kernel->getContainer()->get('test.service_container')->get(Ports::class);

[, $action, $argument] = $_SERVER['argv'];
$order = match ($action) {
    'place' => ($ports->placeOrder)($argument, ['TASSE' => 1], 'lea@exemple.fr'),
    'cancel' => ($ports->cancelOrder)($argument),
    default => throw new InvalidArgumentException('Action inconnue.'),
};
echo $order->reference;
