<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Seulement ce que le Paiement utilise : les articles sont ignorés. */
#[AsMessage(serializedTypeName: 'order.placed.v1')]
final readonly class OrderPlaced
{
    public function __construct(
        public string $orderId,
        public int $totalCents,
    ) {
    }
}
