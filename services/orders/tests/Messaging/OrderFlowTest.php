<?php

namespace App\Tests\Messaging;

use App\Domain\OrderStatus;
use App\Domain\RefusalReason;
use App\Tests\Support\OrderState;
use App\Tests\Support\ReceivesEvents;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * De l'événement reçu à la commande mise à jour, et à ce qu'elle annonce.
 */
final class OrderFlowTest extends KernelTestCase
{
    use ReceivesEvents;

    public function testAnOrderPaidIsConfirmed(): void
    {
        $order = self::order();

        self::receive('payment.requested.v1', ['orderId' => $order->id, 'url' => 'http://127.0.0.1:8085/payer/1', 'deadline' => '2026-12-28T14:32:00+00:00']);
        self::assertSame(OrderStatus::ToPay, self::read($order->reference)->status());

        self::receive('payment.succeeded.v1', ['orderId' => $order->id, 'amountCents' => 1600]);
        self::assertEquals(new OrderState(['confirmed'], ['order.confirmed.v1'], inbox: 2), self::state());
        // Le handler n'a rien envoyé lui-même : c'est le travail du relais.
        self::assertSame([], self::getQueuedMessages('events'));

        $relay = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));
        self::assertSame(0, $relay->execute(['receivers' => ['outbox'], '--limit' => 1, '--time-limit' => 5]), $relay->getDisplay());
        self::assertCount(1, self::getQueuedMessages('events'));
        self::assertSame([], self::state()->outbox);
    }

    public function testAMissingItemRefusesTheOrder(): void
    {
        $order = self::order();

        self::receive('stock.refused.v1', ['orderId' => $order->id, 'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 1]]]);

        self::assertEquals(new OrderState(['refused'], ['order.refused.v1'], inbox: 1), self::state());
        self::assertSame(1, self::read($order->reference)->shortages()[0]->available);
    }

    public function testALatePaymentIsRefusedThenRefunded(): void
    {
        $order = self::order();

        self::receive('payment.failed.v1', ['orderId' => $order->id, 'reason' => 'expired']);
        self::receive('payment.refunded.v1', ['orderId' => $order->id, 'amountCents' => 1600]);

        $read = self::read($order->reference);
        self::assertSame(RefusalReason::Expired, $read->reason());
        self::assertSame(1600, $read->refund()?->cents);
        self::assertEquals(new OrderState(['refused'], ['order.refused.v1'], inbox: 2), self::state());
    }

    /** RabbitMQ redonne un message dont le worker est mort : l'inbox reconnaît son identifiant. */
    public function testTheSameMessageTwiceConfirmsOnce(): void
    {
        $order = self::order();
        $paid = ['orderId' => $order->id, 'amountCents' => 1600];

        self::receive('payment.succeeded.v1', $paid, messageId: 'message-1');
        self::receive('payment.succeeded.v1', $paid, messageId: 'message-1');

        self::assertEquals(new OrderState(['confirmed'], ['order.confirmed.v1'], inbox: 1), self::state());
    }

    /** L'inbox laisse passer un autre identifiant : le métier, lui, n'annonce qu'une fois. */
    public function testTheSameFactInTwoMessagesConfirmsOnce(): void
    {
        $order = self::order();
        $paid = ['orderId' => $order->id, 'amountCents' => 1600];

        self::receive('payment.succeeded.v1', $paid);
        self::receive('payment.succeeded.v1', $paid);

        self::assertEquals(new OrderState(['confirmed'], ['order.confirmed.v1'], inbox: 2), self::state());
    }
}
