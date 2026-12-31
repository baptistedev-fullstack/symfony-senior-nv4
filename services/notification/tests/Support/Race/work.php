<?php

// Un worker de test. « incoming » est en mémoire, donc propre à ce processus : il y met lui-même son message.

use App\Kernel;
use App\Tests\Support\Broker;
use App\Tests\Support\RawMessage;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;

require dirname(__DIR__, 2).'/bootstrap.php';

[, $type, $body, $messageId] = $_SERVER['argv'];
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->get(Broker::class)->account = str_starts_with($type, 'payment.') ? 'payment' : 'orders';
$container->get('messenger.transport.incoming')->send(RawMessage::of($type, $body, $messageId));

$application = new Application($kernel);
$application->setAutoExit(false);
exit($application->run(new ArrayInput(['messenger:consume', 'receivers' => ['incoming'], '--limit' => 1, '--time-limit' => 20, '-vv' => true])));
