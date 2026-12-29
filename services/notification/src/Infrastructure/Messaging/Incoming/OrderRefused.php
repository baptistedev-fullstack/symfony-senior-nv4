<?php

namespace App\Infrastructure\Messaging\Incoming;

use App\Infrastructure\Messaging\AboutAnOrder;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.refused.v1')]
final readonly class OrderRefused implements AboutAnOrder
{
    public function __construct(
        public string $orderId,
        public string $reason,
    ) {
    }
}
