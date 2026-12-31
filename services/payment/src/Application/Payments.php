<?php

namespace App\Application;

use App\Domain\Payment;

interface Payments
{
    /**
     * Verrouille le paiement de cette commande jusqu'à la fin de la transaction, et le rend à jour.
     *
     * @throws PaymentNotFound
     */
    public function getForChange(string $orderId): Payment;

    /**
     * Pareil, mais le crée s'il n'existe pas : le montant et la réservation arrivent dans n'importe quel ordre.
     */
    public function getOrStartForChange(string $orderId): Payment;

    public function save(Payment $payment): void;
}
