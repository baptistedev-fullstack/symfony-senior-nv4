<?php

namespace App\Domain;

/**
 * Pourquoi une commande est refusée : un article demandé au-delà de ce qu'il restait.
 */
final readonly class Shortage
{
    public function __construct(
        public string $ref,
        public int $wanted,
        public int $available,
    ) {
        if ('' === $ref || $available < 0 || $wanted <= $available) {
            throw new \InvalidArgumentException('Un manque demande plus que le disponible.');
        }
    }
}
