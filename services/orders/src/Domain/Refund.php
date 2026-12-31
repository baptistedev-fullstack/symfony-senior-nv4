<?php

namespace App\Domain;

/**
 * L'argent rendu au client. Ce n'est pas un état de la commande, mais une information à part.
 */
final readonly class Refund
{
    public function __construct(
        public int $cents,
        public \DateTimeImmutable $at,
    ) {
        if ($cents < 1) {
            throw new \InvalidArgumentException('Un remboursement rend une somme positive.');
        }
    }
}
