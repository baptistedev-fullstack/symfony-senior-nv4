<?php

namespace App\Domain;

use App\Domain\Event\StockWasRefused;
use App\Domain\Event\StockWasReserved;

/**
 * La réponse du stock à une commande, une seule : acceptée ou refusée, puis rendue si la commande est annulée.
 */
final class Reservation
{
    private const MAX_QUANTITY = 10;

    /** @var array<string, int> */
    private readonly array $quantities;

    /** @var list<Shortage> */
    private readonly array $shortages;

    /** @var list<object> */
    private array $events = [];

    /**
     * @param array<string, int> $quantities
     * @param list<Shortage>     $shortages
     */
    private function __construct(
        public readonly string $orderId,
        array $quantities,
        private ReservationStatus $status,
        array $shortages,
    ) {
        if ('' === $orderId || [] === $quantities) {
            throw new \InvalidArgumentException('Une réservation désigne une commande et ses articles.');
        }
        // Recopiés un à un : une référence PHP gardée par l'appelant changerait la réservation sans passer par elle.
        $wanted = $missing = [];
        foreach ($quantities as $ref => $quantity) {
            // Un vrai entier : la base garde ces quantités en JSON, qui accepterait 2,5.
            if ('' === $ref || !\in_array($quantity, range(1, self::MAX_QUANTITY), true)) {
                throw new \InvalidArgumentException('Un article réservé a une référence et de 1 à '.self::MAX_QUANTITY.' exemplaires.');
            }
            $wanted[$ref] = $quantity;
        }
        if ((ReservationStatus::Refused === $status) !== ([] !== $shortages)) {
            throw new \InvalidArgumentException('Seule une réservation refusée a des manques, et elle en a toujours.');
        }
        foreach ($shortages as $shortage) {
            if (($wanted[$shortage->ref] ?? null) !== $shortage->wanted || isset($missing[$shortage->ref])) {
                throw new \InvalidArgumentException('Un manque désigne un article demandé, avec la quantité demandée, une seule fois.');
            }
            $missing[$shortage->ref] = $shortage;
        }

        $this->quantities = $wanted;
        $this->shortages = array_values($missing);
    }

    /**
     * @param array<string, int> $quantities
     */
    public static function accepted(string $orderId, array $quantities): self
    {
        $reservation = new self($orderId, $quantities, ReservationStatus::Accepted, []);
        $reservation->events[] = new StockWasReserved($orderId);

        return $reservation;
    }

    /**
     * @param array<string, int> $quantities
     * @param list<Shortage>     $shortages
     */
    public static function refused(string $orderId, array $quantities, array $shortages): self
    {
        $reservation = new self($orderId, $quantities, ReservationStatus::Refused, $shortages);
        $reservation->events[] = new StockWasRefused($orderId, $shortages);

        return $reservation;
    }

    /**
     * @param array<string, int> $quantities
     * @param list<Shortage>     $shortages
     */
    public static function restore(string $orderId, array $quantities, ReservationStatus $status, array $shortages): self
    {
        return new self($orderId, $quantities, $status, $shortages);
    }

    /**
     * Vrai la première fois seulement : les articles ne sont rendus qu'une fois.
     */
    public function release(): bool
    {
        if (ReservationStatus::Refused === $this->status) {
            throw new \DomainException('Une réservation refusée n\'a rien à rendre.');
        }
        if (ReservationStatus::Released === $this->status) {
            return false;
        }

        $this->status = ReservationStatus::Released;

        return true;
    }

    public function status(): ReservationStatus
    {
        return $this->status;
    }

    /**
     * @return array<string, int>
     */
    public function quantities(): array
    {
        return $this->quantities;
    }

    /**
     * @return list<Shortage>
     */
    public function shortages(): array
    {
        return $this->shortages;
    }

    /**
     * Rend les événements enregistrés, une seule fois.
     *
     * @return list<object>
     */
    public function pullEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }
}
