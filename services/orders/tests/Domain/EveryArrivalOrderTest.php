<?php

namespace App\Tests\Domain;

use App\Domain\Order;
use App\Domain\OrderStatus;
use App\Domain\RefusalReason;
use App\Domain\Shortage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les messages des autres services arrivent dans n'importe quel ordre, et parfois deux fois. La fin doit être la même.
 */
final class EveryArrivalOrderTest extends TestCase
{
    /** @return iterable<string, array{list<string>, OrderStatus, int}> */
    public static function stories(): iterable
    {
        // Le dernier nombre : combien d'ordres d'arrivée différents, chaque fait arrivant deux fois.
        yield 'payée' => [['demandé', 'payé'], OrderStatus::Confirmed, 6];
        yield 'refusée par le stock' => [['manques'], OrderStatus::Refused, 1];
        yield 'paiement refusé' => [['demandé', 'refusé'], OrderStatus::Refused, 6];
        yield 'en retard puis remboursée' => [['demandé', 'expiré', 'remboursé'], OrderStatus::Refused, 90];
    }

    /** @param list<string> $facts */
    #[DataProvider('stories')]
    public function testEveryArrivalOrderGivesTheSameEnd(array $facts, OrderStatus $expected, int $count): void
    {
        $arrivals = self::arrivals(array_fill_keys($facts, 2));
        self::assertCount($count, $arrivals);

        $ends = [];
        foreach ($arrivals as $arrival) {
            $order = Order::place('1', 'C-0001', 'form', ['TASSE' => 2], new \DateTimeImmutable('2026-12-28 12:00 UTC'));
            $events = $order->pullEvents();
            foreach ($arrival as $fact) {
                self::happen($order, $fact);
                array_push($events, ...$order->pullEvents());
            }
            $ends[implode(', ', $arrival)] = [$order->status(), $order->reason(), $order->shortages(), $order->refund(), $order->paymentRequest(), $events];
        }

        $first = array_first($ends);
        self::assertSame($expected, $first[0] ?? null);
        foreach ($ends as $arrival => $end) {
            self::assertEquals($first, $end, $arrival);
        }
    }

    private static function happen(Order $order, string $fact): void
    {
        $at = new \DateTimeImmutable('2026-12-28 12:20 UTC');
        match ($fact) {
            'demandé' => $order->askPayment('http://banque/1', $at),
            'payé' => $order->confirm(),
            'manques' => $order->refuseForStock([new Shortage('TASSE', 2, 1)]),
            'refusé' => $order->refuseForPayment(RefusalReason::Declined),
            'expiré' => $order->refuseForPayment(RefusalReason::Expired),
            default => $order->recordRefund(1600, $at),
        };
    }

    /**
     * @param array<string, int> $left combien de fois chaque fait doit encore arriver
     *
     * @return list<list<string>> tous les ordres possibles
     */
    private static function arrivals(array $left): array
    {
        if ([] === array_filter($left)) {
            return [[]];
        }
        $arrivals = [];
        foreach (array_keys(array_filter($left)) as $fact) {
            $rest = [$fact => $left[$fact] - 1] + $left;
            foreach (self::arrivals($rest) as $next) {
                $arrivals[] = [$fact, ...$next];
            }
        }

        return $arrivals;
    }
}
