<?php

namespace App\Application;

use App\Domain\Reservation;

interface Reservations
{
    public function find(string $orderId): ?Reservation;

    /** Verrouille la réservation jusqu'à la fin de la transaction, et la rend à jour. */
    public function getForChange(string $orderId): ?Reservation;

    public function add(Reservation $reservation): void;

    public function save(Reservation $reservation): void;
}
