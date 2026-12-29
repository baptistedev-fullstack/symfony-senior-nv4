<?php

namespace App\Domain\Event;

final readonly class OrderWasConfirmed
{
    public function __construct(
        public string $orderId,
        public int $totalCents,
    ) {
        if ('' === $orderId || $totalCents < 1) {
            throw new \InvalidArgumentException('Une confirmation désigne une commande et son total.');
        }
    }
}
