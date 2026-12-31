<?php

namespace App\Application;

use App\Application\Refusal\OrderNotFound;
use App\Domain\Order;
use App\Domain\RefusalReason;
use App\Domain\Shortage;
use Psr\Clock\ClockInterface;

/**
 * Reporte sur la commande ce que disent le Stock et le Paiement. Une commande inconnue est une erreur : le message
 * n'est pas perdu.
 */
final readonly class FollowOrder
{
    public function __construct(
        private Orders $orders,
        private OrderEvents $events,
        private Transaction $transaction,
        private ClockInterface $clock,
    ) {
    }

    public function paymentRequested(string $orderId, string $url, \DateTimeImmutable $deadline): void
    {
        $this->update($orderId, static fn (Order $order) => $order->askPayment($url, $deadline));
    }

    public function paid(string $orderId): void
    {
        $this->update($orderId, static fn (Order $order) => $order->confirm());
    }

    /**
     * @param list<Shortage> $shortages
     */
    public function stockRefused(string $orderId, array $shortages): void
    {
        $this->update($orderId, static fn (Order $order) => $order->refuseForStock($shortages));
    }

    public function paymentFailed(string $orderId, RefusalReason $reason): void
    {
        $this->update($orderId, static fn (Order $order) => $order->refuseForPayment($reason));
    }

    public function refunded(string $orderId, int $cents): void
    {
        $now = $this->clock->now();
        $this->update($orderId, static fn (Order $order) => $order->recordRefund($cents, $now));
    }

    /**
     * @param \Closure(Order): void $change
     */
    private function update(string $orderId, \Closure $change): void
    {
        $this->transaction->run(function () use ($orderId, $change): void {
            $order = $this->orders->getForChange($orderId) ?? throw new OrderNotFound();
            $change($order);
            $this->orders->save($order);
            $this->events->publish(...$order->pullEvents());
        });
    }
}
