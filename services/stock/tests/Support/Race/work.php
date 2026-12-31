<?php

// Un worker de test. « incoming » est en mémoire, donc propre à ce processus : il y met lui-même ses messages.

use App\Kernel;
use App\Tests\Support\RawMessage;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;

require dirname(__DIR__, 2).'/bootstrap.php';

$kernel = new Kernel('test', true);
$application = new Application($kernel);
$application->setAutoExit(false);

// Un par un, dans le même processus : la remise à zéro entre deux messages viderait aussi le transport en mémoire.
foreach (json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR) as $order) {
    $kernel->boot();
    $kernel->getContainer()->get('test.service_container')->get('messenger.transport.incoming')->send(RawMessage::of('order.placed.v1', $order));
    $code = $application->run(new ArrayInput(['messenger:consume', 'receivers' => ['incoming'], '--limit' => 1, '--time-limit' => 20, '-vv' => true]));
    if (0 !== $code) {
        exit($code);
    }
}
