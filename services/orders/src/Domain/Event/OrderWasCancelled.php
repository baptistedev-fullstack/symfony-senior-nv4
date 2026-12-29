<?php

namespace App\Domain\Event;

final readonly class OrderWasCancelled
{
    public function __construct(public string $orderId)
    {
        if ('' === $orderId) {
            throw new \InvalidArgumentException('Une annulation désigne une commande.');
        }
    }
}
