<?php

namespace App\Infrastructure\Messaging\Incoming;

use App\Infrastructure\Messaging\AboutAnOrder;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.confirmed.v1')]
final readonly class OrderConfirmed implements AboutAnOrder
{
    public function __construct(
        public string $orderId,
        public int $totalCents,
    ) {
    }
}
