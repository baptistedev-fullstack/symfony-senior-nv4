<?php

namespace App\Tests\Messaging;

use App\Application\Transaction;
use App\Infrastructure\Persistence\DoctrineTransaction;
use App\Tests\Support\InterruptedTransaction;
use App\Tests\Support\OrderState;
use App\Tests\Support\Ports;
use App\Tests\Support\ReceivesEvents;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PlacingTest extends KernelTestCase
{
    use ReceivesEvents;

    public function testAFailureWhilePlacingLeavesNeitherOrderNorMessage(): void
    {
        $transaction = new InterruptedTransaction(new DoctrineTransaction(self::getContainer()->get(EntityManagerInterface::class)), self::state(...));
        $transaction->failuresLeft = 1;
        self::getContainer()->set(Transaction::class, $transaction);

        try {
            self::getContainer()->get(Ports::class)->placeOrder->__invoke('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001', ['TASSE' => 2], 'lea@exemple.fr');
            self::fail('Panne attendue');
        } catch (\RuntimeException $failure) {
            self::assertSame('Panne après l’envoi.', $failure->getMessage());
        }

        // Tout était écrit au moment de la panne : c'est bien la transaction qui a tout effacé.
        self::assertEquals(new OrderState(['checking'], ['order.placed.v1', 'order.contact.v1']), $transaction->stateAtFailure);
        self::assertEquals(new OrderState(), self::state());
    }
}
