<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.refused.v1')]
final readonly class OrderRefused implements Event
{
    public function __construct(
        public string $orderId,
        public string $reason,
    ) {
    }
}
