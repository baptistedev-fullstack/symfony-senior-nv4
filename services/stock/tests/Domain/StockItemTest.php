<?php

namespace App\Tests\Domain;

use App\Domain\Refusal\InvalidDelivery;
use App\Domain\StockItem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StockItemTest extends TestCase
{
    #[TestWith([0])]
    #[TestWith([1_000_000])]
    public function testOpeningLimits(int $available): void
    {
        $item = StockItem::open('TASSE', $available);

        self::assertSame('TASSE', $item->ref);
        self::assertSame($available, $item->available());
    }

    #[TestWith([-1])]
    #[TestWith([1_000_001])]
    public function testAnImpossibleOpeningIsRefused(int $available): void
    {
        $this->expectException(InvalidDelivery::class);
        StockItem::open('TASSE', $available);
    }

    #[TestWith([1])]
    #[TestWith([10_000])]
    public function testADeliveryAddsUp(int $count): void
    {
        $item = StockItem::open('TASSE', 5);
        $item->receive($count);

        self::assertSame(5 + $count, $item->available());
    }

    #[TestWith([5, 0])]
    #[TestWith([5, -1])]
    #[TestWith([5, 10_001])]
    #[TestWith([999_999, 2])]
    public function testAnInvalidDeliveryChangesNothing(int $available, int $count): void
    {
        $item = StockItem::open('TASSE', $available);

        try {
            $item->receive($count);
            self::fail('InvalidDelivery attendu');
        } catch (InvalidDelivery) {
            self::assertSame($available, $item->available());
        }
    }

    public function testADeliveryMayFillUpExactly(): void
    {
        $item = StockItem::open('TASSE', 999_999);
        $item->receive(1);

        self::assertSame(1_000_000, $item->available());
    }

    public function testTakingAndGivingBack(): void
    {
        $item = StockItem::open('TASSE', 5);

        $item->take(5);
        self::assertSame(0, $item->available());

        $item->giveBack(2);
        self::assertSame(2, $item->available());
    }

    public function testASingleItemCanMove(): void
    {
        $item = StockItem::open('TASSE', 5);

        $item->take(1);
        self::assertSame(4, $item->available());

        $item->giveBack(1);
        self::assertSame(5, $item->available());
    }

    /** Le plafond vaut pour les livraisons : une annulation rend toujours ce qui avait été pris. */
    public function testGivingBackIsNeverBlockedByTheCeiling(): void
    {
        $item = StockItem::open('TASSE', 1_000_000);
        $item->giveBack(3);

        self::assertSame(1_000_003, $item->available());
        self::assertSame(1_000_003, StockItem::restore('TASSE', 1_000_003)->available());

        $this->expectException(InvalidDelivery::class);
        $item->receive(1);
    }

    public function testTakingMoreThanThereIsChangesNothing(): void
    {
        $item = StockItem::open('TASSE', 5);

        try {
            $item->take(6);
            self::fail('DomainException attendue');
        } catch (\DomainException) {
            self::assertSame(5, $item->available());
        }
    }

    #[TestWith(['take', 0])]
    #[TestWith(['take', -1])]
    #[TestWith(['giveBack', 0])]
    #[TestWith(['giveBack', -1])]
    public function testOnlyAPositiveCountMoves(string $action, int $count): void
    {
        $item = StockItem::open('TASSE', 5);

        try {
            $item->$action($count);
            self::fail('InvalidArgumentException attendue');
        } catch (\InvalidArgumentException) {
            self::assertSame(5, $item->available());
        }
    }

    public function testRestoreRefusesANegativeQuantity(): void
    {
        self::assertSame(0, StockItem::restore('TASSE', 0)->available());

        $this->expectException(\InvalidArgumentException::class);
        StockItem::restore('TASSE', -1);
    }

    #[TestWith(['open'])]
    #[TestWith(['restore'])]
    public function testAnItemWithoutReferenceIsRefused(string $factory): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockItem::$factory('', 1);
    }
}
