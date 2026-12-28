<?php

namespace App\Infrastructure\Messaging;

use App\Application\ReserveStock;
use App\Infrastructure\Messaging\Incoming\OrderPlaced;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReserveOnOrderPlaced
{
    public function __construct(private ReserveStock $reserveStock)
    {
    }

    public function __invoke(OrderPlaced $message): void
    {
        $wanted = [];
        foreach ($message->items as $item) {
            // Additionnées : le contrat n'interdit pas deux lignes pour le même produit.
            $wanted[$item->ref] = ($wanted[$item->ref] ?? 0) + $item->quantity;
        }

        ($this->reserveStock)($message->orderId, $wanted);
    }
}
