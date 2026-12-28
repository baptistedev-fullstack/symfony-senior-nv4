<?php

namespace App\Domain;

/**
 * Service de domaine : « tout ou rien » porte sur plusieurs articles, donc sur aucun agrégat seul.
 */
final class StockRoom
{
    /**
     * @param array<string, int>       $wanted
     * @param array<string, StockItem> $items  par référence ; un produit absent n'a rien de disponible
     */
    public function reserve(string $orderId, array $wanted, array $items): Reservation
    {
        $shortages = [];
        foreach ($wanted as $ref => $quantity) {
            $available = isset($items[$ref]) ? $items[$ref]->available() : 0;
            if ($quantity > $available) {
                $shortages[] = new Shortage($ref, $quantity, $available);
            }
        }
        if ([] !== $shortages) {
            return Reservation::refused($orderId, $wanted, $shortages);
        }

        // La réservation d'abord : une demande impossible est refusée avant de toucher au stock.
        $reservation = Reservation::accepted($orderId, $wanted);
        foreach ($wanted as $ref => $quantity) {
            $items[$ref]->take($quantity);
        }

        return $reservation;
    }
}
