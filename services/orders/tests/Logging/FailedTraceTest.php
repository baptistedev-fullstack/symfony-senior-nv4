<?php

namespace App\Tests\Logging;

use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * « failed » garde la trace de l'erreur. Sans « zend.exception_ignore_args », PHP y recopie le début de chaque argument.
 */
final class FailedTraceTest extends KernelTestCase
{
    use ReceivesEvents;

    public function testNoValueOfTheMessageStaysInTheTrace(): void
    {
        // Une commande inconnue : l'erreur traverse des fonctions qui reçoivent les valeurs du message.
        self::receive('payment.requested.v1', ['orderId' => '01920000-0000-7000-8000-000000000000', 'url' => 'http://secret.exemple/payer', 'deadline' => '2030-01-01T00:00:00+00:00']);

        $headers = $this->failedHeaders();
        self::assertStringContainsString('OrderNotFound', $headers);
        self::assertStringNotContainsString('secret.exemple', $headers);
        self::assertStringNotContainsString('01920000', $headers);
    }

    public function testNoPartOfTheReferenceStaysInTheTrace(): void
    {
        $order = self::order();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE orders SET total_cents = 1');

        self::receive('payment.succeeded.v1', ['orderId' => $order->id, 'amountCents' => 1600]);

        $headers = $this->failedHeaders();
        self::assertStringContainsString('CorruptedOrder', $headers);
        // La trace coupait chaque texte à quinze caractères : treize des seize tirés au hasard.
        self::assertStringNotContainsString(substr($order->reference, 0, 15), $headers);
    }

    private function failedHeaders(): string
    {
        $headers = self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT headers FROM messenger_messages WHERE queue_name = 'failed'");
        self::assertCount(1, $headers);

        return $headers[0];
    }
}
