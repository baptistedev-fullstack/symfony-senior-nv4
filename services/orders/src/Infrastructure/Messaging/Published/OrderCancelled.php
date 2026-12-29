<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'order.cancelled.v1')]
final readonly class OrderCancelled implements Event
{
    public function __construct(public string $orderId)
    {
    }
}
