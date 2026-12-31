<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Tous les articles de la commande sont réservés. */
#[AsMessage(serializedTypeName: 'stock.reserved.v1')]
final readonly class StockReserved implements Event
{
    public function __construct(public string $orderId)
    {
    }
}
