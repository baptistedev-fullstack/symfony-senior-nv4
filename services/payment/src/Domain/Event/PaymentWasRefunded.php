<?php

namespace App\Domain\Event;

final readonly class PaymentWasRefunded
{
    public function __construct(
        public string $orderId,
        public int $cents,
    ) {
        if ('' === $orderId || $cents < 1) {
            throw new \InvalidArgumentException('Un remboursement fait désigne une commande et son montant.');
        }
    }
}
