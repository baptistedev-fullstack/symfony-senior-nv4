<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.cancelled.v1')]
final readonly class OrderCancelled
{
    public function __construct(public string $orderId)
    {
    }
}
