<?php

namespace App\Tests\Domain;

use App\Domain\ReservationStatus;
use App\Domain\Shortage;
use App\Domain\StockItem;
use App\Domain\StockRoom;
use PHPUnit\Framework\TestCase;

final class StockRoomTest extends TestCase
{
    public function testEverythingAvailableIsTaken(): void
    {
        $items = self::items(['A1' => 2, 'B1' => 5]);

        $reservation = (new StockRoom())->reserve('commande', ['A1' => 2, 'B1' => 3], $items);

        self::assertSame(ReservationStatus::Accepted, $reservation->status());
        self::assertSame('commande', $reservation->orderId);
        self::assertSame(['A1' => 2, 'B1' => 3], $reservation->quantities());
        self::assertSame([0, 2], [$items['A1']->available(), $items['B1']->available()]);
    }

    public function testNothingIsTakenWhenOneItemIsMissing(): void
    {
        $items = self::items(['A1' => 5, 'B1' => 1]);

        $reservation = (new StockRoom())->reserve('commande', ['A1' => 2, 'B1' => 3], $items);

        self::assertSame(ReservationStatus::Refused, $reservation->status());
        self::assertSame(['A1' => 2, 'B1' => 3], $reservation->quantities());
        self::assertSame([5, 1], [$items['A1']->available(), $items['B1']->available()]);
        self::assertEquals([new Shortage('B1', 3, 1)], $reservation->shortages());
    }

    public function testEveryShortageIsListed(): void
    {
        $items = self::items(['A1' => 1, 'B1' => 0]);

        $reservation = (new StockRoom())->reserve('commande', ['A1' => 2, 'B1' => 3, 'INCONNU' => 1], $items);

        self::assertEquals([new Shortage('A1', 2, 1), new Shortage('B1', 3, 0), new Shortage('INCONNU', 1, 0)], $reservation->shortages());
        self::assertSame(1, $items['A1']->available());
    }

    public function testAnImpossibleRequestTakesNothing(): void
    {
        $items = self::items(['A1' => 5, 'B1' => 5]);

        try {
            (new StockRoom())->reserve('commande', ['A1' => 2, 'B1' => 0], $items);
            self::fail('InvalidArgumentException attendue');
        } catch (\InvalidArgumentException) {
            self::assertSame([5, 5], [$items['A1']->available(), $items['B1']->available()]);
        }
    }

    /**
     * @param array<string, int> $available
     *
     * @return array<string, StockItem>
     */
    private static function items(array $available): array
    {
        $items = [];
        foreach ($available as $ref => $count) {
            $items[$ref] = StockItem::open($ref, $count);
        }

        return $items;
    }
}
