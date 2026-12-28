<?php

namespace App\Domain\Event;

use App\Domain\Shortage;

final readonly class StockWasRefused
{
    /** @var list<Shortage> */
    public array $shortages;

    /**
     * @param list<Shortage> $shortages
     */
    public function __construct(
        public string $orderId,
        array $shortages,
    ) {
        if ('' === $orderId || [] === $shortages) {
            throw new \InvalidArgumentException('Un refus du stock désigne une commande et ce qui manque.');
        }
        if (\count(array_column($shortages, 'ref', 'ref')) !== \count($shortages)) {
            throw new \InvalidArgumentException('Un article manque une seule fois.');
        }
        // Recopiés : l'appelant ne garde aucune référence PHP sur les manques.
        $this->shortages = array_map(static fn (Shortage $shortage): Shortage => $shortage, $shortages);
    }
}
