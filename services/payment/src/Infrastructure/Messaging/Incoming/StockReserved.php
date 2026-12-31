<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'stock.reserved.v1')]
final readonly class StockReserved
{
    public function __construct(public string $orderId)
    {
    }
}
