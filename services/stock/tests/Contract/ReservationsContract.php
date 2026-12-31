<?php

namespace App\Tests\Contract;

use App\Application\Reservations;
use App\Application\Transaction;
use App\Domain\Reservation;
use App\Domain\ReservationStatus;
use App\Domain\Shortage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ce que tout adaptateur de Reservations doit faire. Il part vide.
 */
trait ReservationsContract
{
    private const ORDER = '0192f000-0000-7000-8000-000000000001';
    private const OTHER_ORDER = '0192f000-0000-7000-8000-000000000002';

    abstract private function reservations(): Reservations;

    abstract private function transaction(): Transaction;

    /** @return class-string<\Throwable> ce que lève l'adaptateur pour un identifiant en double */
    abstract private function duplicateError(): string;

    /** @return iterable<string, array{ReservationStatus, list<Shortage>}> */
    public static function storedReservations(): iterable
    {
        yield 'acceptée' => [ReservationStatus::Accepted, []];
        yield 'refusée' => [ReservationStatus::Refused, [new Shortage('THEIERE', 3, 1), new Shortage('BOL', 1, 0)]];
        yield 'rendue' => [ReservationStatus::Released, []];
    }

    /**
     * @param list<Shortage> $shortages
     */
    #[DataProvider('storedReservations')]
    public function testAReservationComesBackIdentical(ReservationStatus $status, array $shortages): void
    {
        $reservations = $this->reservations();
        $reservation = self::reservation($status, $shortages);
        $this->transaction()->run(static fn () => $reservations->add($reservation));

        self::assertEquals($reservation, $reservations->find(self::ORDER));
        self::assertEquals($reservation, $this->transaction()->run(static fn () => $reservations->getForChange(self::ORDER)));
    }

    public function testAnUnknownReservationGivesNothing(): void
    {
        $reservations = $this->reservations();
        $this->transaction()->run(static fn () => $reservations->add(self::reservation()));

        self::assertNull($reservations->find(self::OTHER_ORDER));
        self::assertNull($this->transaction()->run(static fn () => $reservations->getForChange(self::OTHER_ORDER)));
    }

    public function testAChangeIsKeptOnlyWhenSaved(): void
    {
        $reservations = $this->reservations();
        $added = self::reservation();
        $this->transaction()->run(static fn () => $reservations->add($added));
        $added->release();
        $this->transaction()->run(static fn () => $reservations->getForChange(self::ORDER)?->release());
        self::assertSame(ReservationStatus::Accepted, $reservations->find(self::ORDER)?->status());

        $this->transaction()->run(static function () use ($reservations): void {
            $reservation = $reservations->getForChange(self::ORDER) ?? throw new \LogicException();
            $reservation->release();
            $reservations->save($reservation);
        });
        self::assertSame(ReservationStatus::Released, $reservations->find(self::ORDER)?->status());
    }

    public function testAnOrderHasOnlyOneReservation(): void
    {
        $reservations = $this->reservations();
        $this->transaction()->run(static fn () => $reservations->add(self::reservation()));

        $this->expectException($this->duplicateError());
        $this->transaction()->run(static fn () => $reservations->add(self::reservation()));
    }

    /**
     * @param list<Shortage> $shortages
     */
    private static function reservation(ReservationStatus $status = ReservationStatus::Accepted, array $shortages = []): Reservation
    {
        return Reservation::restore(self::ORDER, ['THEIERE' => 3, 'BOL' => 1], $status, $shortages);
    }
}
