<?php

namespace App\Tests\Domain;

use App\Domain\Event\BankMustBeAsked;
use App\Domain\Event\PaymentFailed;
use App\Domain\Event\PaymentSucceeded;
use App\Domain\Event\PaymentWasRefunded;
use App\Domain\Event\PaymentWasRequested;
use App\Domain\Event\RefundIsDue;
use App\Domain\Payment;
use App\Domain\PaymentStatus;
use App\Domain\RefundStatus;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Des messages au hasard, acceptés ou refusés : l'argent du client est toujours au bon endroit.
 * Pour rejouer un échec : SEED=1234 composer test:domaine.
 */
final class RandomPaymentTest extends TestCase
{
    public function testMoneyIsNeverLostNorRefundedTwice(): void
    {
        $seed = false === getenv('SEED') ? random_int(1, 1_000_000) : (int) getenv('SEED');
        $random = new Randomizer(new Mt19937($seed));
        $limit = new \DateTimeImmutable('2026-12-28 12:15:00 UTC');
        $reached = $refusals = [];

        for ($sequence = 0; $sequence < 1000; ++$sequence) {
            $payment = Payment::start('1');
            $told = [];
            $received = $cancelled = false;

            for ($step = 0; $step < 15; ++$step) {
                $where = "SEED=$seed, suite $sequence, geste $step";
                // De part et d'autre de la limite.
                $now = $limit->modify(\sprintf('%+d seconds', $random->getInt(-2, 2)));
                $cents = 0 === $random->getInt(0, 9) ? 1599 : 1600;
                $action = ['learnAmount', 'learnReservation', 'open', 'receive', 'decline', 'expire', 'abandon', 'cancel', 'refunded'][$random->getInt(0, 8)];
                $before = clone $payment;

                try {
                    match ($action) {
                        'learnAmount' => $payment->learnAmount(1600, $limit),
                        'learnReservation' => $payment->learnReservation($limit),
                        'open' => $payment->open('banque-1', 'http://banque/1'),
                        'receive' => $payment->receive('banque-1', $cents, $now),
                        'decline' => $payment->decline('banque-1'),
                        'expire' => $payment->expire($now),
                        'abandon' => $payment->abandon(),
                        'cancel' => $payment->cancel(),
                        'refunded' => $payment->refunded(),
                    };
                    $received = $received || 'receive' === $action;
                    $cancelled = $cancelled || 'cancel' === $action;
                } catch (\DomainException $refusal) {
                    $refusals[$refusal::class] = true;
                    self::assertEquals($before, $payment, $where);
                }

                foreach ($payment->pullEvents() as $event) {
                    $told[$event::class] = ($told[$event::class] ?? 0) + 1;
                }
                $status = $payment->status();
                $reached[$status->value.' '.$payment->refund()->value] = true;

                // Rien n'est annoncé deux fois, et jamais une réussite et un échec.
                self::assertSame([], array_filter($told, static fn (int $times): bool => $times > 1), $where);
                self::assertSame(PaymentStatus::Paid === $status, isset($told[PaymentSucceeded::class]), $where);
                self::assertSame(PaymentStatus::Failed === $status, isset($told[PaymentFailed::class]), $where);
                // Payé : rendu seulement après une annulation. Échoué : rendu dès que de l'argent est reçu.
                $mustGiveBack = match ($status) {
                    PaymentStatus::Paid => $cancelled,
                    PaymentStatus::Failed => $received,
                    default => false,
                };
                self::assertSame($mustGiveBack, isset($told[RefundIsDue::class]), $where);
                self::assertSame($mustGiveBack, RefundStatus::None !== $payment->refund(), $where);
                self::assertSame(RefundStatus::Done === $payment->refund(), isset($told[PaymentWasRefunded::class]), $where);

                // Ce que le paiement est devenu doit pouvoir se relire depuis la base.
                self::assertEquals($payment, Payment::restore($payment->orderId, $status, $payment->cents(), $payment->isReserved(), $payment->deadline(), $payment->bankId(), $payment->reason(), $payment->refund()), $where);
            }
            $reached += $told;
        }

        // Des suites qui n'atteindraient pas tout ne prouveraient rien : six événements, et neuf états avec leur remboursement.
        $events = [BankMustBeAsked::class, PaymentWasRequested::class, PaymentSucceeded::class, PaymentFailed::class, RefundIsDue::class, PaymentWasRefunded::class];
        self::assertSame([], array_diff($events, array_keys($reached)), "SEED=$seed");
        self::assertCount(9 + \count($events), $reached, "SEED=$seed : ".implode(', ', array_keys($reached)));
        self::assertCount(3, $refusals, "SEED=$seed : ".implode(', ', array_keys($refusals)));
    }
}
