<?php

namespace App\Domain\Event;

final readonly class StockWasReserved
{
    public function __construct(public string $orderId)
    {
        if ('' === $orderId) {
            throw new \InvalidArgumentException('Une réponse du stock désigne une commande.');
        }
    }
}
