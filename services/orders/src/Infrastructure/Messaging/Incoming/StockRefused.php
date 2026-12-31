<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'stock.refused.v1')]
final readonly class StockRefused
{
    /**
     * @param list<MissingItem> $shortages
     */
    public function __construct(
        public string $orderId,
        public array $shortages,
    ) {
    }
}
