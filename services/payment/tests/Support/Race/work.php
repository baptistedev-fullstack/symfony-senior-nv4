<?php

// Un cas d'usage, comme le lancerait un worker.

use App\Infrastructure\Web\BankWebhookConsumer;
use App\Kernel;
use App\Tests\Support\Ports;
use Symfony\Component\RemoteEvent\RemoteEvent;

require dirname(__DIR__, 2).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$ports = $kernel->getContainer()->get('test.service_container')->get(Ports::class);

[, $action, $orderId] = $_SERVER['argv'];
match ($action) {
    'amount' => $ports->preparePayment->amount($orderId, 1600),
    'reservation' => $ports->preparePayment->reservation($orderId),
    // Payé à temps, à la seconde de la limite, mais annoncé bien après.
    'received' => $ports->settlePayment->received($orderId, 'banque-1', 1600, new DateTimeImmutable('2020-01-01 12:15:00 UTC')),
    'expired' => $ports->settlePayment->expired($orderId),
    // Le webhook de la banque, une fois sa signature acceptée.
    'webhook' => $kernel->getContainer()->get('test.service_container')->get(BankWebhookConsumer::class)->consume(new RemoteEvent('payment.paid', 'webhook-1', ['data' => ['reference' => $orderId], 'type' => 'payment.paid'])),
    default => throw new InvalidArgumentException('Action inconnue.'),
};
