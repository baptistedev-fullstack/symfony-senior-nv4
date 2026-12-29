<?php

namespace App\Domain\Event;

/** Reste dans ce service : la demande à faire à la banque. */
final readonly class BankMustBeAsked
{
    public function __construct(
        public string $orderId,
        public int $cents,
        public \DateTimeImmutable $deadline,
    ) {
        if ('' === $orderId || $cents < 1) {
            throw new \InvalidArgumentException('Une demande à la banque désigne une commande et son montant.');
        }
    }
}
