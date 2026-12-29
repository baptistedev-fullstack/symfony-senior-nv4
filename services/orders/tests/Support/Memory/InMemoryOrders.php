<?php

namespace App\Tests\Support\Memory;

use App\Application\Orders;
use App\Domain\Order;

final class InMemoryOrders implements Orders
{
    /** @var array<string, Order> */
    private array $orders = [];

    public function __construct(private readonly InMemoryTransaction $transaction)
    {
    }

    public function ofForm(string $formId): ?Order
    {
        $this->transaction->requireOpen('lock form');

        return $this->first(static fn (Order $order): bool => $order->formId === $formId);
    }

    public function byReference(string $reference): ?Order
    {
        return $this->first(static fn (Order $order): bool => $order->reference === $reference);
    }

    public function getForChange(string $id): ?Order
    {
        $this->transaction->requireOpen('lock order');

        return isset($this->orders[$id]) ? self::copy($this->orders[$id]) : null;
    }

    public function add(Order $order): void
    {
        $this->transaction->requireOpen('add order');
        $taken = static fn (Order $other): bool => $other->id === $order->id || $other->formId === $order->formId || $other->reference === $order->reference;
        if (null !== $this->first($taken)) {
            throw new \LogicException("La commande {$order->id} existe déjà.");
        }
        $this->orders[$order->id] = self::copy($order);
    }

    public function save(Order $order): void
    {
        $this->transaction->requireOpen('save order');
        if (!isset($this->orders[$order->id])) {
            throw new \LogicException("La commande {$order->id} n'existe pas.");
        }
        $this->orders[$order->id] = self::copy($order);
    }

    /**
     * @param \Closure(Order): bool $matches
     */
    private function first(\Closure $matches): ?Order
    {
        $order = array_find($this->orders, $matches);

        return null === $order ? null : self::copy($order);
    }

    private static function copy(Order $order): Order
    {
        return Order::restore($order->id, $order->reference, $order->formId, $order->lines, $order->total(), $order->placedAt, $order->status(), $order->paymentRequest(), $order->reason(), $order->shortages(), $order->refund());
    }
}
