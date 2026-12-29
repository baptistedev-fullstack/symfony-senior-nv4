<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Une commande est passée : le stock et le paiement peuvent commencer. */
#[AsMessage(serializedTypeName: 'order.placed.v1')]
final readonly class OrderPlaced implements Event
{
    /**
     * @param list<array{ref: string, quantity: int}> $items une seule ligne par produit
     */
    public function __construct(
        public string $orderId,
        public array $items,
        public int $totalCents,
    ) {
    }
}
