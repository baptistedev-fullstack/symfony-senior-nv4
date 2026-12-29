<?php

namespace App\Application;

use App\Domain\Payment;

interface Payments
{
    /**
     * Verrouille le paiement de cette commande jusqu'à la fin de la transaction, et le rend à jour. S'il n'existe pas,
     * il est créé : le premier message d'une commande peut être n'importe lequel.
     */
    public function getForChange(string $orderId): Payment;

    public function save(Payment $payment): void;
}
