<?php

namespace App\Domain;

/**
 * Une ligne achetée, figée : le nom et le prix du jour de la commande.
 */
final readonly class OrderLine
{
    public const MAX_QUANTITY = 10;

    public function __construct(
        public string $ref,
        public string $name,
        public Money $unitPrice,
        public int $quantity,
    ) {
        if ('' === $ref || '' === $name || $unitPrice->cents < 1) {
            throw new \InvalidArgumentException('Une ligne a une référence, un nom et un prix.');
        }
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new \InvalidArgumentException('Une ligne compte de 1 à '.self::MAX_QUANTITY.' exemplaires.');
        }
    }

    public function total(): Money
    {
        return $this->unitPrice->times($this->quantity);
    }
}
