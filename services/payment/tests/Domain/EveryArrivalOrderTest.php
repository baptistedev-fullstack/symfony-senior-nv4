<?php

namespace App\Tests\Domain;

use App\Domain\Event\PaymentWasRequested;
use App\Domain\Payment;
use App\Domain\PaymentStatus;
use App\Domain\RefundStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les messages peuvent se croiser et arriver deux fois : la fin doit être la même.
 *
 * Une histoire est faite d'étapes. Dans une étape, tous les ordres sont possibles. La suivante, elle, ne peut pas
 * commencer avant : la banque ne répond pas avant d'être interrogée, et on ne rembourse pas avant de l'avoir demandé.
 */
final class EveryArrivalOrderTest extends TestCase
{
    private const KNOWN = ['montant', 'réservé'];

    /** @return iterable<string, array{list<list<string>>, PaymentStatus, RefundStatus, int}> */
    public static function stories(): iterable
    {
        // Le dernier nombre : combien d'ordres d'arrivée différents, chaque fait arrivant deux fois.
        yield 'payée' => [[self::KNOWN, ['page', 'payé']], PaymentStatus::Paid, RefundStatus::None, 36];
        yield 'refusée par la banque' => [[self::KNOWN, ['page', 'refusé']], PaymentStatus::Failed, RefundStatus::None, 36];
        yield 'payée trop tard' => [[self::KNOWN, ['page', 'délai dépassé', 'payé en retard']], PaymentStatus::Failed, RefundStatus::Due, 540];
        yield 'payée à une banque crue injoignable' => [[self::KNOWN, ['abandon'], ['page', 'payé'], ['remboursé']], PaymentStatus::Failed, RefundStatus::Done, 36];
        yield 'annulée' => [[self::KNOWN, ['page', 'payé'], ['annulé'], ['remboursé']], PaymentStatus::Paid, RefundStatus::Done, 36];
    }

    /** @param list<list<string>> $stages */
    #[DataProvider('stories')]
    public function testEveryArrivalOrderGivesTheSameEnd(array $stages, PaymentStatus $status, RefundStatus $refund, int $count): void
    {
        $arrivals = [[]];
        foreach ($stages as $facts) {
            $next = self::arrivals(array_fill_keys($facts, 2));
            $arrivals = array_merge(...array_map(static fn (array $before): array => array_map(static fn (array $after): array => [...$before, ...$after], $next), $arrivals));
        }
        self::assertCount($count, $arrivals);

        $ends = [];
        foreach ($arrivals as $arrival) {
            $payment = Payment::start('1');
            $events = [];
            foreach ($arrival as $fact) {
                self::happen($payment, $fact);
                array_push($events, ...$payment->pullEvents());
            }
            // L'adresse de paiement ne sert plus à une commande déjà payée ou échouée : cet événement peut manquer.
            $events = array_values(array_filter($events, static fn (object $event): bool => !$event instanceof PaymentWasRequested));
            $ends[implode(', ', $arrival)] = [$payment, $events];
        }

        $first = array_first($ends) ?? self::fail('Aucune arrivée');
        self::assertSame([$status, $refund], [$first[0]->status(), $first[0]->refund()]);
        foreach ($ends as $arrival => $end) {
            self::assertEquals($first, $end, $arrival);
        }
    }

    private static function happen(Payment $payment, string $fact): void
    {
        $limit = new \DateTimeImmutable('2026-12-28 12:15 UTC');
        match ($fact) {
            'montant' => $payment->learnAmount(1600, $limit),
            'réservé' => $payment->learnReservation($limit),
            'page' => $payment->open('banque-1', 'http://banque/1'),
            'payé' => $payment->receive('banque-1', 1600, $limit),
            'payé en retard' => $payment->receive('banque-1', 1600, $limit->modify('+5 seconds')),
            'refusé' => $payment->decline('banque-1'),
            'délai dépassé' => $payment->expire($limit->modify('+1 second')),
            'abandon' => $payment->abandon(),
            'annulé' => $payment->cancel(),
            default => $payment->refunded(),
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
