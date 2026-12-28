<?php

namespace App\Tests\Domain;

use App\Domain\Event\StockWasRefused;
use App\Domain\Event\StockWasReserved;
use App\Domain\Reservation;
use App\Domain\ReservationStatus;
use App\Domain\Shortage;
use App\Domain\StockItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ReservationTest extends TestCase
{
    public function testAnAcceptedReservationRecordsOneEvent(): void
    {
        $reservation = Reservation::accepted('commande', ['TASSE' => 2]);

        self::assertSame('commande', $reservation->orderId);
        self::assertSame(ReservationStatus::Accepted, $reservation->status());
        self::assertSame(['TASSE' => 2], $reservation->quantities());
        self::assertSame([], $reservation->shortages());
        self::assertEquals([new StockWasReserved('commande')], $reservation->pullEvents());
        self::assertSame([], $reservation->pullEvents());
    }

    public function testARefusedReservationRecordsItsShortages(): void
    {
        $shortages = [new Shortage('TASSE', 2, 1)];

        $reservation = Reservation::refused('commande', ['TASSE' => 2], $shortages);

        self::assertSame(ReservationStatus::Refused, $reservation->status());
        self::assertSame($shortages, $reservation->shortages());
        self::assertEquals([new StockWasRefused('commande', $shortages)], $reservation->pullEvents());
        self::assertSame([], $reservation->pullEvents());
    }

    public function testReleasingTwiceGivesBackOnce(): void
    {
        $item = StockItem::open('TASSE', 3);
        $reservation = Reservation::restore('commande', ['TASSE' => 2], ReservationStatus::Accepted, []);

        foreach ([true, false] as $first) {
            self::assertSame($first, $released = $reservation->release());
            if ($released) {
                $item->giveBack($reservation->quantities()['TASSE']);
            }
        }

        self::assertSame(5, $item->available());
        self::assertSame(ReservationStatus::Released, $reservation->status());
        self::assertSame([], $reservation->pullEvents());
    }

    public function testARefusedReservationCannotBeReleased(): void
    {
        $reservation = Reservation::refused('commande', ['TASSE' => 2], [new Shortage('TASSE', 2, 1)]);
        $reservation->pullEvents();

        try {
            $reservation->release();
            self::fail('DomainException attendue');
        } catch (\DomainException) {
            self::assertSame(ReservationStatus::Refused, $reservation->status());
            self::assertSame([], $reservation->pullEvents());
        }
    }

    /** @return iterable<string, array{string, array<string, int>, ReservationStatus, list<Shortage>}> */
    public static function corrupted(): iterable
    {
        $shortages = [new Shortage('TASSE', 2, 1)];

        yield 'sans commande' => ['', ['TASSE' => 2], ReservationStatus::Accepted, []];
        yield 'sans article' => ['commande', [], ReservationStatus::Accepted, []];
        yield 'quantité nulle' => ['commande', ['TASSE' => 0], ReservationStatus::Accepted, []];
        yield 'onze exemplaires' => ['commande', ['THEIERE' => 1, 'TASSE' => 11], ReservationStatus::Accepted, []];
        yield 'référence vide' => ['commande', ['TASSE' => 2, '' => 1], ReservationStatus::Accepted, []];
        yield 'refusée sans manque' => ['commande', ['TASSE' => 2], ReservationStatus::Refused, []];
        yield 'acceptée avec un manque' => ['commande', ['TASSE' => 2], ReservationStatus::Accepted, $shortages];
        yield 'rendue avec un manque' => ['commande', ['TASSE' => 2], ReservationStatus::Released, $shortages];
    }

    /**
     * @param array<string, int> $quantities
     * @param list<Shortage>     $shortages
     */
    #[DataProvider('corrupted')]
    public function testRestoreRefusesAnImpossibleReservation(string $orderId, array $quantities, ReservationStatus $status, array $shortages): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Reservation::restore($orderId, $quantities, $status, $shortages);
    }

    /** @return iterable<string, array{string, array<string, int>, list<Shortage>}> */
    public static function impossibleAnswers(): iterable
    {
        $wanted = ['TASSE' => 2, 'THEIERE' => 1];
        $missing = new Shortage('TASSE', 2, 1);

        yield 'sans commande' => ['', $wanted, [$missing]];
        yield 'référence vide' => ['commande', ['TASSE' => 2, '' => 1], [$missing]];
        yield 'quantité nulle' => ['commande', ['TASSE' => 2, 'THEIERE' => 0], [$missing]];
        yield 'onze exemplaires' => ['commande', ['TASSE' => 2, 'THEIERE' => 11], [$missing]];
        yield 'aucun manque' => ['commande', $wanted, []];
        yield 'article absent de la demande' => ['commande', $wanted, [new Shortage('LAMPE', 9, 0)]];
        yield 'plus que la quantité demandée' => ['commande', $wanted, [new Shortage('TASSE', 3, 1)]];
        yield 'moins que la quantité demandée' => ['commande', $wanted, [new Shortage('TASSE', 1, 0)]];
        yield 'quantité d’un autre article' => ['commande', $wanted, [new Shortage('THEIERE', 2, 1)]];
        yield 'même article deux fois' => ['commande', $wanted, [$missing, new Shortage('TASSE', 2, 0)]];
        yield 'un vrai manque, puis un étranger' => ['commande', $wanted, [$missing, new Shortage('LAMPE', 1, 0)]];
    }

    /**
     * @param array<string, int> $quantities
     * @param list<Shortage>     $shortages
     */
    #[DataProvider('impossibleAnswers')]
    public function testARefusalAnswersTheRequest(string $orderId, array $quantities, array $shortages): void
    {
        foreach ([
            static fn (): Reservation => Reservation::refused($orderId, $quantities, $shortages),
            static fn (): Reservation => Reservation::restore($orderId, $quantities, ReservationStatus::Refused, $shortages),
        ] as $forge) {
            try {
                $forge();
                self::fail('InvalidArgumentException attendue');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @param array<string, int> $quantities */
    #[TestWith(['', ['TASSE' => 1]])]
    #[TestWith(['commande', []])]
    #[TestWith(['commande', ['' => 1]])]
    #[TestWith(['commande', ['TASSE' => 0]])]
    #[TestWith(['commande', ['TASSE' => 11]])]
    public function testAnImpossibleRequestCannotBeAccepted(string $orderId, array $quantities): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Reservation::accepted($orderId, $quantities);
    }

    public function testEveryItemMayBeMissing(): void
    {
        $shortages = [new Shortage('THEIERE', 1, 0), new Shortage('TASSE', 2, 1)];

        self::assertSame($shortages, Reservation::refused('commande', ['TASSE' => 2, 'THEIERE' => 1], $shortages)->shortages());
    }

    /** Une référence PHP gardée sur une case d'un tableau permettrait de changer la réservation sans passer par elle. */
    public function testTheCallerKeepsNoHoldOnAReservation(): void
    {
        $quantity = 2;
        $quantities = ['TASSE' => &$quantity];
        $shortage = $missing = new Shortage('TASSE', 2, 1);
        $shortages = [&$shortage];

        $refused = Reservation::refused('commande', $quantities, $shortages);
        $event = new StockWasRefused('commande', $shortages);
        $quantity = 999;
        $shortage = new Shortage('LAMPE', 9, 0);

        self::assertSame(['TASSE' => 2], $refused->quantities());
        self::assertSame([$missing], $refused->shortages());
        self::assertSame([$missing], $event->shortages);
        self::assertEquals([$event], $refused->pullEvents());
    }

    public function testAReservationHoldsUpToTenOfEachProduct(): void
    {
        $quantities = ['TASSE' => 1, 'THEIERE' => 10];

        self::assertSame($quantities, Reservation::restore('commande', $quantities, ReservationStatus::Accepted, [])->quantities());
    }

    public function testARestoredReservationRecordsNothing(): void
    {
        self::assertSame([], Reservation::restore('commande', ['TASSE' => 1], ReservationStatus::Released, [])->pullEvents());
    }

    #[TestWith(['', 1, 0])]
    #[TestWith(['TASSE', 0, 0])]
    #[TestWith(['TASSE', 2, -1])]
    #[TestWith(['TASSE', 2, 2])]
    public function testAnInvalidShortageCannotBeBuilt(string $ref, int $wanted, int $available): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Shortage($ref, $wanted, $available);
    }

    public function testEventsHoldWhatTheyAnnounce(): void
    {
        foreach ([
            static fn (): object => new StockWasReserved(''),
            static fn (): object => new StockWasRefused('', [new Shortage('TASSE', 1, 0)]),
            static fn (): object => new StockWasRefused('commande', []),
            static fn (): object => new StockWasRefused('commande', [new Shortage('TASSE', 1, 0), new Shortage('TASSE', 1, 0)]),
        ] as $label => $forge) {
            try {
                $forge();
                self::fail("Événement $label accepté");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
