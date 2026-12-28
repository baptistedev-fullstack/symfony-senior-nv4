<?php

namespace App\Tests\Support\Memory;

use App\Application\Reservations;
use App\Domain\Reservation;

final class InMemoryReservations implements Reservations
{
    /** @var array<string, Reservation> */
    private array $reservations = [];

    public function __construct(private readonly InMemoryTransaction $transaction)
    {
    }

    public function find(string $orderId): ?Reservation
    {
        $this->transaction->note('find reservation');

        return isset($this->reservations[$orderId]) ? self::copy($this->reservations[$orderId]) : null;
    }

    public function getForChange(string $orderId): ?Reservation
    {
        $this->transaction->requireOpen('lock reservation');

        return isset($this->reservations[$orderId]) ? self::copy($this->reservations[$orderId]) : null;
    }

    public function add(Reservation $reservation): void
    {
        $this->transaction->requireOpen('add reservation');
        if (isset($this->reservations[$reservation->orderId])) {
            throw new \LogicException("La commande {$reservation->orderId} a déjà sa réservation.");
        }
        $this->reservations[$reservation->orderId] = self::copy($reservation);
    }

    public function save(Reservation $reservation): void
    {
        $this->transaction->requireOpen('save reservation');
        if (!isset($this->reservations[$reservation->orderId])) {
            throw new \LogicException("La commande {$reservation->orderId} n'a pas de réservation.");
        }
        $this->reservations[$reservation->orderId] = self::copy($reservation);
    }

    private static function copy(Reservation $reservation): Reservation
    {
        return Reservation::restore($reservation->orderId, $reservation->quantities(), $reservation->status(), $reservation->shortages());
    }
}
