<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Seulement ce que Stock utilise : le total, présent dans le contrat, est ignoré. */
#[AsMessage(serializedTypeName: 'order.placed.v1')]
final readonly class OrderPlaced
{
    /**
     * @param list<OrderedItem> $items
     */
    public function __construct(
        public string $orderId,
        public array $items,
    ) {
    }
}
