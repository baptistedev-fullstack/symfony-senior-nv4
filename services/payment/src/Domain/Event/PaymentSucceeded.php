<?php

namespace App\Domain\Event;

final readonly class PaymentSucceeded
{
    public function __construct(
        public string $orderId,
        public int $cents,
    ) {
        if ('' === $orderId || $cents < 1) {
            throw new \InvalidArgumentException('Un paiement réussi désigne une commande et son montant.');
        }
    }
}
