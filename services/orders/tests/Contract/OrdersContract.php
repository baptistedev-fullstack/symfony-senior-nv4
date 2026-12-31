<?php

namespace App\Tests\Contract;

use App\Application\Orders;
use App\Application\Transaction;
use App\Domain\Money;
use App\Domain\Order;
use App\Domain\OrderLine;
use App\Domain\OrderStatus;
use App\Domain\PaymentRequest;
use App\Domain\Refund;
use App\Domain\RefusalReason;
use App\Domain\Shortage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ce que tout adaptateur de Orders doit faire. Il part vide.
 */
trait OrdersContract
{
    private const ID = '0192f000-0000-7000-8000-000000000001';
    private const OTHER_ID = '0192f000-0000-7000-8000-000000000002';
    private const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';
    private const OTHER_FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0002';

    abstract private function orders(): Orders;

    abstract private function transaction(): Transaction;

    /** @return class-string<\Throwable> ce que lève l'adaptateur pour un doublon, quel que soit le champ : rien ne reste en mémoire d'une transaction à l'autre */
    abstract private function duplicateError(): string;

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function storedOrders(): iterable
    {
        $at = new \DateTimeImmutable('2026-12-28 23:45:00 UTC');

        yield 'en vérification' => [[]];
        yield 'à payer' => [['status' => OrderStatus::ToPay, 'paymentRequest' => new PaymentRequest('http://127.0.0.1:8085/payer/1', $at)]];
        yield 'confirmée' => [['status' => OrderStatus::Confirmed]];
        yield 'refusée par le stock, avec ses manques' => [['status' => OrderStatus::Refused, 'reason' => RefusalReason::Stock, 'shortages' => [new Shortage('THEIERE', 3, 1), new Shortage('TASSE', 2, 0)]]];
        yield 'annulée et remboursée' => [['status' => OrderStatus::Cancelled, 'refund' => new Refund(10600, $at)]];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('storedOrders')]
    public function testAnOrderComesBackIdentical(array $state): void
    {
        $orders = $this->orders();
        $order = self::order($state);
        $this->transaction()->run(static fn () => $orders->add($order));

        self::assertEquals($order, $orders->byReference('C-0001'));
        self::assertEquals($order, $this->transaction()->run(static fn () => $orders->getForChange(self::ID)));
        self::assertEquals($order, $this->transaction()->run(static fn () => $orders->ofForm(self::FORM)));
    }

    public function testAnUnknownOrderGivesNothing(): void
    {
        $orders = $this->orders();
        $this->transaction()->run(static fn () => $orders->add(self::order()));

        self::assertNull($orders->byReference('C-ABSENTE'));
        self::assertNull($this->transaction()->run(static fn () => $orders->getForChange(self::OTHER_ID)));
        self::assertNull($this->transaction()->run(static fn () => $orders->ofForm(self::OTHER_FORM)));
    }

    public function testAChangeIsKeptOnlyWhenSaved(): void
    {
        $orders = $this->orders();
        $this->transaction()->run(static fn () => $orders->add(self::order()));

        $this->transaction()->run(static fn () => $orders->getForChange(self::ID)?->confirm());
        $orders->byReference('C-0001')?->confirm();
        self::assertSame(OrderStatus::Checking, $orders->byReference('C-0001')?->status());

        $this->transaction()->run(static function () use ($orders): void {
            $order = $orders->getForChange(self::ID) ?? throw new \LogicException();
            $order->refuseForStock([new Shortage('THEIERE', 3, 1)]);
            $orders->save($order);
        });

        $read = $orders->byReference('C-0001');
        self::assertSame(OrderStatus::Refused, $read?->status());
        self::assertEquals([new Shortage('THEIERE', 3, 1)], $read->shortages());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function duplicates(): iterable
    {
        yield 'même identifiant' => [self::ID, 'C-0002', self::OTHER_FORM];
        yield 'même référence' => [self::OTHER_ID, 'C-0001', self::OTHER_FORM];
        yield 'même formulaire' => [self::OTHER_ID, 'C-0002', self::FORM];
    }

    #[DataProvider('duplicates')]
    public function testADuplicateIsRefused(string $id, string $reference, string $formId): void
    {
        $orders = $this->orders();
        $this->transaction()->run(static fn () => $orders->add(self::order()));

        $this->expectException($this->duplicateError());
        $this->transaction()->run(static fn () => $orders->add(self::order(['id' => $id, 'reference' => $reference, 'formId' => $formId])));
    }

    /** @param array<string, mixed> $changes */
    private static function order(array $changes = []): Order
    {
        // L'ordre des lignes n'est pas alphabétique : il doit être gardé tel quel.
        $lines = [new OrderLine('THEIERE', 'Théière', Money::ofCents(3000), 3), new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 2)];

        return Order::restore(...array_replace([
            'id' => self::ID,
            'reference' => 'C-0001',
            'formId' => self::FORM,
            'lines' => $lines,
            'total' => Money::ofCents(10600),
            'placedAt' => new \DateTimeImmutable('2026-12-28 23:30:45 UTC'),
            'status' => OrderStatus::Checking,
            'paymentRequest' => null,
            'reason' => null,
            'shortages' => [],
            'refund' => null,
        ], $changes));
    }
}
