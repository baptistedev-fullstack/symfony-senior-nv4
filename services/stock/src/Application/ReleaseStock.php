<?php

namespace App\Application;

/**
 * Remet en stock les articles d'une commande annulée ou jamais payée, une seule fois.
 */
final readonly class ReleaseStock
{
    public function __construct(
        private StockItems $items,
        private Reservations $reservations,
        private Transaction $transaction,
    ) {
    }

    public function __invoke(string $orderId): void
    {
        $this->transaction->run(function () use ($orderId): void {
            // Pas encore de réservation : le message doit être repris, pas oublié.
            $reservation = $this->reservations->getForChange($orderId)
                ?? throw new \DomainException("Aucune réservation pour la commande $orderId.");
            if (!$reservation->release()) {
                return;
            }

            $quantities = $reservation->quantities();
            $items = $this->items->getForChange(array_keys($quantities));
            foreach ($quantities as $ref => $quantity) {
                $items[$ref]->giveBack($quantity);
                $this->items->save($items[$ref]);
            }
            $this->reservations->save($reservation);
        });
    }
}
