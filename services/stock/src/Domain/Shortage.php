<?php

namespace App\Domain;

/**
 * Un article demandé au-delà de ce qu'il reste.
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
