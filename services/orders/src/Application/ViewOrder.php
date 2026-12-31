<?php

namespace App\Application;

use App\Application\Refusal\OrderNotFound;
use App\Domain\Order;

final readonly class ViewOrder
{
    public function __construct(private Orders $orders)
    {
    }

    public function __invoke(string $reference): Order
    {
        return $this->orders->byReference($reference) ?? throw new OrderNotFound();
    }
}
