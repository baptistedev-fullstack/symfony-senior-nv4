<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Rien n'est réservé, voici tout ce qui manque. */
#[AsMessage(serializedTypeName: 'stock.refused.v1')]
final readonly class StockRefused implements Event
{
    /**
     * @param list<array{ref: string, wanted: int, available: int}> $shortages
     */
    public function __construct(
        public string $orderId,
        public array $shortages,
    ) {
    }
}
