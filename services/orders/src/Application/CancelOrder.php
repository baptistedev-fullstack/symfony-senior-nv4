<?php

namespace App\Application;

use App\Application\Refusal\OrderNotFound;
use App\Domain\Order;
use Psr\Clock\ClockInterface;

final readonly class CancelOrder
{
    public function __construct(
        private Orders $orders,
        private OrderEvents $events,
        private Transaction $transaction,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(string $reference): Order
    {
        return $this->transaction->run(function () use ($reference): Order {
            $id = $this->orders->byReference($reference)->id ?? throw new OrderNotFound();
            // Relue sous verrou : deux annulations simultanées n'en publient qu'une.
            $order = $this->orders->getForChange($id) ?? throw new OrderNotFound();
            $order->cancel($this->clock->now());
            $this->orders->save($order);
            $this->events->publish(...$order->pullEvents());

            return $order;
        });
    }
}
