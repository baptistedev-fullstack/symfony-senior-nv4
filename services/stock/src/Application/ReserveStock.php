<?php

namespace App\Application;

use App\Domain\StockRoom;

/**
 * Répond à une commande, une seule fois, même si la demande est reçue deux fois.
 */
final readonly class ReserveStock
{
    public function __construct(
        private StockItems $items,
        private Reservations $reservations,
        private StockEvents $events,
        private Transaction $transaction,
    ) {
    }

    /**
     * @param array<string, int> $wanted
     */
    public function __invoke(string $orderId, array $wanted): void
    {
        $this->transaction->run(function () use ($orderId, $wanted): void {
            // Les articles d'abord : un doublon traité en même temps attend ici, puis voit la réservation.
            // Sans aucun article connu, rien n'attend : le second doublon est refusé à l'ajout, et sa reprise voit la réservation.
            $items = $this->items->getForChange(array_keys($wanted));
            if (null !== $this->reservations->find($orderId)) {
                return;
            }

            $reservation = (new StockRoom())->reserve($orderId, $wanted, $items);
            $this->reservations->add($reservation);
            foreach ($items as $item) {
                $this->items->save($item);
            }
            $this->events->publish(...$reservation->pullEvents());
        });
    }
}
