<?php

namespace App\Domain\Event;

final readonly class PaymentWasRequested
{
    public function __construct(
        public string $orderId,
        public string $url,
        public \DateTimeImmutable $deadline,
    ) {
        if ('' === $orderId || '' === $url) {
            throw new \InvalidArgumentException('Une demande de paiement désigne une commande et une adresse.');
        }
    }
}
