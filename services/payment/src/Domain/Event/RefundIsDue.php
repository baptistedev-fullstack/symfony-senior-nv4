<?php

namespace App\Domain\Event;

/** Reste dans ce service : le remboursement à demander à la banque. */
final readonly class RefundIsDue
{
    public function __construct(
        public string $orderId,
        public string $bankId,
        public int $cents,
    ) {
        if ('' === $orderId || '' === $bankId || $cents < 1) {
            throw new \InvalidArgumentException('Un remboursement désigne une commande, un paiement de la banque et un montant.');
        }
    }
}
