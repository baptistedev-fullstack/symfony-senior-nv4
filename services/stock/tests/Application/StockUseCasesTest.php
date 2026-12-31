<?php

namespace App\Tests\Application;

use App\Application\ReceiveStock;
use App\Application\Refusal\UnknownItem;
use App\Application\ReleaseStock;
use App\Application\ReserveStock;
use App\Domain\Event\StockWasRefused;
use App\Domain\Event\StockWasReserved;
use App\Domain\ReservationStatus;
use App\Domain\Shortage;
use App\Domain\StockItem;
use App\Tests\Support\Memory\InMemoryReservations;
use App\Tests\Support\Memory\InMemoryStockEvents;
use App\Tests\Support\Memory\InMemoryStockItems;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\TestCase;

final class StockUseCasesTest extends TestCase
{
    private InMemoryTransaction $transaction;
    private InMemoryStockItems $items;
    private InMemoryReservations $reservations;
    private InMemoryStockEvents $events;
    private ReserveStock $reserve;
    private ReleaseStock $release;

    protected function setUp(): void
    {
        $this->transaction = new InMemoryTransaction();
        $this->items = new InMemoryStockItems($this->transaction);
        $this->reservations = new InMemoryReservations($this->transaction);
        $this->events = new InMemoryStockEvents($this->transaction);
        $this->reserve = new ReserveStock($this->items, $this->reservations, $this->events, $this->transaction);
        $this->release = new ReleaseStock($this->items, $this->reservations, $this->transaction);
        $this->transaction->run(function (): void {
            $this->items->add(StockItem::open('TASSE', 5));
            $this->items->add(StockItem::open('THEIERE', 2));
        });
        $this->transaction->journal = [];
    }

    public function testReservingTakesTheStockAndAnswers(): void
    {
        ($this->reserve)('commande', ['THEIERE' => 1, 'TASSE' => 2]);

        // Les articles d'abord : un doublon traité en même temps attend ici, puis voit la réservation.
        self::assertSame(['lock items', 'find reservation', 'add reservation', 'save item', 'save item', 'publish'], $this->transaction->journal);
        self::assertSame(['TASSE' => 3, 'THEIERE' => 1], $this->available());
        self::assertEquals([new StockWasReserved('commande')], $this->events->published);
    }

    public function testAShortageTakesNothingAndSaysWhy(): void
    {
        ($this->reserve)('commande', ['TASSE' => 1, 'THEIERE' => 3]);

        self::assertSame(['TASSE' => 5, 'THEIERE' => 2], $this->available());
        self::assertSame(ReservationStatus::Refused, $this->reservations->find('commande')?->status());
        self::assertEquals([new StockWasRefused('commande', [new Shortage('THEIERE', 3, 2)])], $this->events->published);
    }

    public function testARepeatedOrderPlacedReservesOnce(): void
    {
        ($this->reserve)('commande', ['TASSE' => 2]);
        ($this->reserve)('commande', ['TASSE' => 2]);

        self::assertSame(3, $this->available()['TASSE']);
        self::assertCount(1, $this->events->published);
    }

    public function testCancellingGivesTheStockBackOnce(): void
    {
        ($this->reserve)('commande', ['THEIERE' => 2, 'TASSE' => 2]);
        $this->transaction->journal = [];

        ($this->release)('commande');

        // La réservation est verrouillée avant d'être lue : un doublon simultané ne rend pas deux fois.
        self::assertSame(['lock reservation', 'lock items', 'save item', 'save item', 'save reservation'], $this->transaction->journal);

        ($this->release)('commande');

        self::assertSame(['TASSE' => 5, 'THEIERE' => 2], $this->available());
        self::assertSame(ReservationStatus::Released, $this->reservations->find('commande')?->status());
    }

    public function testReleasingAnUnknownReservationFails(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('commande');
        ($this->release)('commande');
    }

    public function testADeliveryIsSaved(): void
    {
        (new ReceiveStock($this->items, $this->transaction))('TASSE', 20);

        self::assertSame(25, $this->available()['TASSE']);
    }

    public function testADeliveryOfAnUnknownItemIsRefused(): void
    {
        $this->expectException(UnknownItem::class);
        (new ReceiveStock($this->items, $this->transaction))('ABSENT', 20);
    }

    /** @return array<string, int> */
    private function available(): array
    {
        return $this->transaction->run(fn (): array => array_map(
            static fn (StockItem $item): int => $item->available(),
            $this->items->getForChange(['TASSE', 'THEIERE']),
        ));
    }
}
