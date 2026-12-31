<?php

namespace App\Tests\Contract;

use App\Application\Reservations;
use App\Tests\Support\Memory\InMemoryReservations;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\TestCase;

final class InMemoryReservationsTest extends TestCase
{
    use ReservationsContract;

    private ?InMemoryTransaction $transaction = null;

    private function reservations(): Reservations
    {
        return new InMemoryReservations($this->transaction());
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
