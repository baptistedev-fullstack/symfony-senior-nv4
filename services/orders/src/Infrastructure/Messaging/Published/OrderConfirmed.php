<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.confirmed.v1')]
final readonly class OrderConfirmed implements Event
{
    public function __construct(
        public string $orderId,
        public int $totalCents,
    ) {
    }
}
