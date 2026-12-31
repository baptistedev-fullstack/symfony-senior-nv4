<?php

namespace App\Tests\Contract;

use App\Application\StockItems;
use App\Application\Transaction;
use App\Domain\StockItem;

/**
 * Ce que tout adaptateur de StockItems doit faire. Il part vide.
 */
trait StockItemsContract
{
    abstract private function stockItems(): StockItems;

    abstract private function transaction(): Transaction;

    /** @return class-string<\Throwable> ce que lève l'adaptateur pour un identifiant en double */
    abstract private function duplicateError(): string;

    public function testItemsComeBackIdenticalAndSortedByReference(): void
    {
        $items = $this->stockItems();
        $this->transaction()->run(static function () use ($items): void {
            $items->add(StockItem::open('THEIERE', 2));
            $items->add(StockItem::open('BOL', 0));
            // Au-delà du plafond des livraisons, après une annulation.
            $items->add(StockItem::restore('TASSE', 1_000_003));
        });

        $read = $this->transaction()->run(static fn () => $items->getForChange(['THEIERE', 'ABSENT', 'BOL', 'TASSE']));

        // Ceci prouve l'ordre du résultat, pas celui des verrous : seule une course entre deux processus le peut.
        self::assertSame(['BOL', 'TASSE', 'THEIERE'], array_keys($read));
        self::assertEquals([StockItem::open('BOL', 0), StockItem::restore('TASSE', 1_000_003), StockItem::open('THEIERE', 2)], array_values($read));
    }

    public function testOnlyTheRequestedItemsAreReturned(): void
    {
        $items = $this->stockItems();
        $this->transaction()->run(static fn () => $items->add(StockItem::open('BOL', 1)));

        self::assertSame([], $this->transaction()->run(static fn () => $items->getForChange([])));
        self::assertSame([], $this->transaction()->run(static fn () => $items->getForChange(['ABSENT'])));
    }

    public function testAChangeIsKeptOnlyWhenSaved(): void
    {
        $items = $this->stockItems();
        $added = StockItem::open('TASSE', 5);
        $this->transaction()->run(static fn () => $items->add($added));
        $added->take(1);
        $this->transaction()->run(static fn () => $items->getForChange(['TASSE'])['TASSE']->take(2));
        self::assertSame(5, $this->available($items));

        $this->transaction()->run(static function () use ($items): void {
            $item = $items->getForChange(['TASSE'])['TASSE'];
            $item->take(4);
            $items->save($item);
        });
        self::assertSame(1, $this->available($items));
    }

    public function testAnItemIsNeverAddedTwice(): void
    {
        $items = $this->stockItems();
        $this->transaction()->run(static fn () => $items->add(StockItem::open('TASSE', 5)));

        $this->expectException($this->duplicateError());
        $this->transaction()->run(static fn () => $items->add(StockItem::open('TASSE', 1)));
    }

    private function available(StockItems $items): int
    {
        return $this->transaction()->run(static fn (): int => $items->getForChange(['TASSE'])['TASSE']->available());
    }
}
