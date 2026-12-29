<?php

namespace App\Tests\Contract;

use App\Application\Orders;
use App\Application\Transaction;
use App\Tests\Support\Memory\InMemoryOrders;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\TestCase;

final class InMemoryOrdersTest extends TestCase
{
    use OrdersContract;

    private InMemoryTransaction $transaction;
    private InMemoryOrders $orders;

    protected function setUp(): void
    {
        $this->transaction = new InMemoryTransaction();
        $this->orders = new InMemoryOrders($this->transaction);
    }

    private function orders(): Orders
    {
        return $this->orders;
    }

    private function transaction(): Transaction
    {
        return $this->transaction;
    }

    private function duplicateError(): string
    {
        return \LogicException::class;
    }
}
