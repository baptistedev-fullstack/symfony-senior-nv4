<?php

namespace App\Domain;

/**
 * Où payer, et jusqu'à quand.
 */
final readonly class PaymentRequest
{
    public function __construct(
        public string $url,
        public \DateTimeImmutable $deadline,
    ) {
        if ('' === $url) {
            throw new \InvalidArgumentException('Une demande de paiement a une adresse.');
        }
    }
}
