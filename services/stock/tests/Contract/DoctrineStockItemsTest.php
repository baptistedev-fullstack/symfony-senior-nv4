<?php

namespace App\Tests\Contract;

use App\Application\StockItems;
use App\Domain\StockItem;
use App\Infrastructure\Persistence\StockItemRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineStockItemsTest extends KernelTestCase
{
    use DoctrineAdapter;
    use StockItemsContract;

    public function testALockedItemIsReadAgain(): void
    {
        $items = $this->stockItems();
        $this->transaction()->run(static fn () => $items->add(StockItem::open('TASSE', 5)));

        $item = $this->transaction()->run(function () use ($items) {
            $this->manager()->find(StockItemRecord::class, 'TASSE');
            $this->changeElsewhere('UPDATE stock_item SET available = 1');

            return $items->getForChange(['TASSE'])['TASSE'];
        });

        self::assertSame(1, $item->available());
    }

    private function stockItems(): StockItems
    {
        return $this->ports()->stockItems;
    }
}
