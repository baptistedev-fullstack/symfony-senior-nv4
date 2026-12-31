<?php

namespace App\Tests\Contract;

use App\Application\StockItems;
use App\Tests\Support\Memory\InMemoryStockItems;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\TestCase;

final class InMemoryStockItemsTest extends TestCase
{
    use StockItemsContract;

    private ?InMemoryTransaction $transaction = null;

    private function stockItems(): StockItems
    {
        return new InMemoryStockItems($this->transaction());
    }

    private function transaction(): InMemoryTransaction
    {
        return $this->transaction ??= new InMemoryTransaction();
    }

    private function duplicateError(): string
    {
        return \LogicException::class;
    }
}
