<?php

namespace App\Infrastructure\Messaging\Incoming;

use App\Infrastructure\Messaging\AboutAnOrder;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.cancelled.v1')]
final readonly class OrderCancelled implements AboutAnOrder
{
    public function __construct(
        public string $orderId,
    ) {
    }
}
