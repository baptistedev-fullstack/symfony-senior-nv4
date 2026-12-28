<?php

namespace App\Tests\Messaging;

use App\Tests\Support\ReceivesEvents;
use App\Tests\Support\StockState;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * D'un événement reçu à la réponse envoyée.
 */
final class StockFlowTest extends KernelTestCase
{
    use ReceivesEvents;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    public function testAnOrderIsReservedAndAnswered(): void
    {
        self::openStock(['TASSE' => 5, 'THEIERE' => 2]);

        self::receive('order.placed.v1', self::orderPlaced(self::ORDER, ['THEIERE' => 1, 'TASSE' => 2]));
        self::assertEquals(new StockState(['TASSE' => 3, 'THEIERE' => 1], ['accepted'], ['stock.reserved.v1'], inbox: 1), self::state());
        // Le handler n'a rien envoyé lui-même : c'est le travail du relais.
        self::assertSame([], self::getQueuedMessages('events'));

        $relay = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));
        self::assertSame(0, $relay->execute(['receivers' => ['outbox'], '--limit' => 1, '--time-limit' => 5]), $relay->getDisplay());
        self::assertCount(1, self::getQueuedMessages('events'));
        self::assertSame([], self::state()->outbox);
    }

    public function testAnOrderWithAMissingItemIsRefused(): void
    {
        self::openStock(['TASSE' => 1]);

        self::receive('order.placed.v1', self::orderPlaced(self::ORDER, ['TASSE' => 2, 'THEIERE' => 1]));

        self::assertEquals(new StockState(['TASSE' => 1], ['refused'], ['stock.refused.v1'], inbox: 1), self::state());
    }

    public function testTwoLinesOfTheSameItemAddUp(): void
    {
        self::openStock(['TASSE' => 5]);
        $line = ['ref' => 'TASSE', 'quantity' => 2];

        self::receive('order.placed.v1', ['orderId' => self::ORDER, 'items' => [$line, $line], 'totalCents' => 3200]);

        self::assertSame(['TASSE' => 1], self::state()->stock);
    }

    /** RabbitMQ redonne un message dont le worker est mort : l'inbox reconnaît son identifiant. */
    public function testTheSameMessageTwiceReservesOnce(): void
    {
        self::openStock(['TASSE' => 5]);
        $placed = self::orderPlaced(self::ORDER, ['TASSE' => 2]);

        self::receive('order.placed.v1', $placed, messageId: 'message-1');
        self::receive('order.placed.v1', $placed, messageId: 'message-1');

        self::assertEquals(new StockState(['TASSE' => 3], ['accepted'], ['stock.reserved.v1'], inbox: 1), self::state());
    }

    /** L'inbox laisse passer un autre identifiant : le métier, lui, ne répond qu'une fois par commande. */
    public function testTheSameOrderInTwoMessagesReservesOnce(): void
    {
        self::openStock(['TASSE' => 5]);
        $placed = self::orderPlaced(self::ORDER, ['TASSE' => 2]);

        self::receive('order.placed.v1', $placed);
        self::receive('order.placed.v1', $placed);

        self::assertEquals(new StockState(['TASSE' => 3], ['accepted'], ['stock.reserved.v1'], inbox: 2), self::state());
    }

    public function testAPaymentFailureThenACancellationGivesBackOnce(): void
    {
        self::openStock(['TASSE' => 5]);
        self::receive('order.placed.v1', self::orderPlaced(self::ORDER, ['TASSE' => 2]));

        self::receive('payment.failed.v1', ['orderId' => self::ORDER, 'reason' => 'expired']);
        self::assertSame(['TASSE' => 5], self::state()->stock);
        self::receive('order.cancelled.v1', ['orderId' => self::ORDER]);

        self::assertEquals(new StockState(['TASSE' => 5], ['released'], ['stock.reserved.v1'], inbox: 3), self::state());
    }
}
