<?php

namespace App\Infrastructure\Persistence;

use App\Application\Reservations;
use App\Domain\Reservation;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineReservations implements Reservations
{
    public function __construct(
        private EntityManagerInterface $manager,
        private ReservationTranslator $translator,
    ) {
    }

    /**
     * Jamais de verrou ici : ReserveStock tient déjà les articles, que ReleaseStock demande après la réservation.
     * Un verrou les ferait s'attendre l'un l'autre.
     */
    public function find(string $orderId): ?Reservation
    {
        $record = $this->manager->find(ReservationRecord::class, $orderId);

        return null === $record ? null : $this->translator->toDomain($record);
    }

    public function getForChange(string $orderId): ?Reservation
    {
        // Avec un verrou, find() relit la ligne même si Doctrine la connaît déjà.
        $record = $this->manager->find(ReservationRecord::class, $orderId, LockMode::PESSIMISTIC_WRITE);

        return null === $record ? null : $this->translator->toDomain($record);
    }

    public function add(Reservation $reservation): void
    {
        $record = new ReservationRecord();
        $this->translator->copy($reservation, $record);
        $this->manager->persist($record);
        $this->manager->flush();
    }

    public function save(Reservation $reservation): void
    {
        $record = $this->manager->find(ReservationRecord::class, $reservation->orderId)
            ?? throw new \LogicException("La commande {$reservation->orderId} n'a pas de réservation.");
        $this->translator->copy($reservation, $record);
        $this->manager->flush();
    }
}
