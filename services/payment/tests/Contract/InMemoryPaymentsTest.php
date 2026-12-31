<?php

namespace App\Tests\Contract;

use App\Application\Payments;
use App\Application\Transaction;
use App\Tests\Support\Memory\InMemoryPayments;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\TestCase;

final class InMemoryPaymentsTest extends TestCase
{
    use PaymentsContract;

    private InMemoryTransaction $transaction;
    private InMemoryPayments $payments;

    protected function setUp(): void
    {
        $this->transaction = new InMemoryTransaction();
        $this->payments = new InMemoryPayments($this->transaction);
    }

    private function payments(): Payments
    {
        return $this->payments;
    }

    private function transaction(): Transaction
    {
        return $this->transaction;
    }
}
