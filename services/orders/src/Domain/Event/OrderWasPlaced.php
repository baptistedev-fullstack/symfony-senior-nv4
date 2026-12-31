<?php

namespace App\Domain\Event;

use App\Domain\OrderLine;

final readonly class OrderWasPlaced
{
    /** @var list<OrderLine> */
    public array $lines;

    /**
     * @param list<OrderLine> $lines
     */
    public function __construct(
        public string $orderId,
        array $lines,
        public int $totalCents,
    ) {
        if ('' === $orderId || [] === $lines || $totalCents < 1) {
            throw new \InvalidArgumentException('Une commande passée a un identifiant, des lignes et un total.');
        }
        // Le Stock reçoit une quantité par produit.
        if (\count(array_column($lines, 'ref', 'ref')) !== \count($lines)) {
            throw new \InvalidArgumentException('Un produit tient sur une seule ligne.');
        }
        // Recopiées : l'appelant ne garde aucune référence PHP sur les lignes.
        $this->lines = array_map(static fn (OrderLine $line): OrderLine => $line, $lines);
    }
}
