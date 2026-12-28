<?php

namespace App\Tests\Contract;

use App\Application\Reservations;
use App\Domain\ReservationStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineReservationsTest extends KernelTestCase
{
    use DoctrineAdapter;
    use ReservationsContract;

    public function testALockedReservationIsReadAgain(): void
    {
        $reservations = $this->reservations();
        $this->transaction()->run(static fn () => $reservations->add(self::reservation()));

        $reservation = $this->transaction()->run(function () use ($reservations) {
            self::assertSame(ReservationStatus::Accepted, $reservations->find(self::ORDER)?->status());
            $this->changeElsewhere("UPDATE reservation SET status = 'released'");

            return $reservations->getForChange(self::ORDER);
        });

        self::assertSame(ReservationStatus::Released, $reservation?->status());
    }

    private function reservations(): Reservations
    {
        return $this->ports()->reservations;
    }
}
