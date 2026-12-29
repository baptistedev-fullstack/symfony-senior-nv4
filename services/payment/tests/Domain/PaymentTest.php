<?php

namespace App\Tests\Domain;

use App\Domain\ContradictoryAnswer;
use App\Domain\CorruptedPayment;
use App\Domain\Event\BankMustBeAsked;
use App\Domain\Event\PaymentFailed;
use App\Domain\Event\PaymentSucceeded;
use App\Domain\Event\PaymentWasRefunded;
use App\Domain\Event\PaymentWasRequested;
use App\Domain\Event\RefundIsDue;
use App\Domain\FailureReason;
use App\Domain\Payment;
use App\Domain\PaymentStatus;
use App\Domain\RefundStatus;
use App\Domain\WrongAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PaymentTest extends TestCase
{
    private const ORDER = '0192f000-0000-7000-8000-000000000001';
    private const BANK = 'banque-1';
    private const URL = 'http://127.0.0.1:8085/payer/banque-1';

    public function testAPaymentStartsKnowingNothing(): void
    {
        $payment = Payment::start(self::ORDER);

        self::assertSame(self::ORDER, $payment->orderId);
        self::assertSame([PaymentStatus::Waiting, null, false, null, null, null, RefundStatus::None, []], self::snapshot($payment));
    }

    /** @param list<string> $messages */
    #[TestWith([['learnAmount', 'learnReservation']])]
    #[TestWith([['learnReservation', 'learnAmount']])]
    #[TestWith([['learnAmount', 'learnAmount', 'learnReservation', 'learnReservation', 'learnAmount']])]
    #[TestWith([['learnReservation', 'learnReservation', 'learnAmount', 'learnAmount', 'learnReservation']])]
    public function testAmountAndReservationInBothOrders(array $messages): void
    {
        $payment = Payment::start(self::ORDER);
        $events = [];

        foreach ($messages as $message) {
            self::act($payment, $message);
            array_push($events, ...$payment->pullEvents());
        }

        self::assertSame(PaymentStatus::Asked, $payment->status());
        self::assertEquals([new BankMustBeAsked(self::ORDER, 1600, self::limit())], $events);
    }

    /** Un total est figé à la commande : un second, différent, est une anomalie à toute étape. */
    #[DataProvider('knownAmounts')]
    public function testAnotherTotalIsAnAnomaly(Payment $payment): void
    {
        $before = self::snapshot($payment);

        try {
            $payment->learnAmount(800, self::limit());
            self::fail('Second total accepté.');
        } catch (ContradictoryAnswer) {
            self::assertEquals($before, self::snapshot($payment));
        }
    }

    /** @return iterable<string, array{Payment}> */
    public static function knownAmounts(): iterable
    {
        yield 'en attente de la réservation' => [self::after('learnAmount')];
        foreach ([PaymentStatus::Asked, PaymentStatus::Open, PaymentStatus::Paid, PaymentStatus::Failed] as $status) {
            yield $status->value => [self::paymentIn($status)];
        }
    }

    /** Elle fait partie de la demande : recalculée, la banque refuserait la relance. */
    public function testTheDeadlineIsFixedOnce(): void
    {
        $payment = Payment::start(self::ORDER);
        // Avec un seul des deux faits, rien n'est encore demandé : le délai n'a pas commencé.
        $payment->learnAmount(1600, self::limit()->modify('-1 hour'));
        self::assertNull($payment->deadline());

        $payment->learnReservation(self::limit());
        $payment->learnReservation(self::limit()->modify('+1 hour'));
        $payment->learnAmount(1600, self::limit()->modify('+1 hour'));

        self::assertEquals(self::limit(), $payment->deadline());
    }

    /** La base ne garde que la seconde : la date annoncée doit être celle qui sera relue. */
    public function testTheDeadlineIsKeptToTheSecondAndInUtc(): void
    {
        $payment = Payment::start(self::ORDER);
        $payment->learnAmount(1600, self::limit());
        $payment->learnReservation(new \DateTimeImmutable('2026-12-28 13:15:00.900000', new \DateTimeZone('Europe/Paris')));

        self::assertSame('2026-12-28T12:15:00.000000+00:00', $payment->deadline()?->format('Y-m-d\TH:i:s.uP'));
        self::assertEquals([new BankMustBeAsked(self::ORDER, 1600, self::limit())], $payment->pullEvents());
    }

    /**
     * Toutes les cases du tableau : « — » ne change rien, « retenu » attend l'autre moitié, « remboursement » rend
     * l'argent sans changer l'état.
     *
     * @return iterable<string, array{PaymentStatus, string, PaymentStatus|string}>
     */
    public static function transitions(): iterable
    {
        $refused = \DomainException::class;
        $table = [
            //                    Waiting,   Asked,                 Open,                  Paid,                       Failed
            'learnAmount' => ['retenu', '—', '—', '—', '—'],
            'learnReservation' => ['retenu', '—', '—', '—', '—'],
            'open' => [$refused, PaymentStatus::Open, '—', '—', '—'],
            'receive' => [$refused, PaymentStatus::Paid, PaymentStatus::Paid, '—', 'remboursement'],
            'receiveLate' => [$refused, PaymentStatus::Failed, PaymentStatus::Failed, '—', 'remboursement'],
            'decline' => [$refused, PaymentStatus::Failed, PaymentStatus::Failed, ContradictoryAnswer::class, '—'],
            'expireInTime' => ['—', '—', '—', '—', '—'],
            'expire' => ['—', '—', PaymentStatus::Failed, '—', '—'],
            'abandon' => ['—', PaymentStatus::Failed, '—', '—', '—'],
            'cancel' => [$refused, $refused, $refused, 'remboursement', $refused],
        ];
        foreach ($table as $action => $row) {
            foreach (PaymentStatus::cases() as $i => $from) {
                yield "$from->value, $action" => [$from, $action, $row[$i]];
            }
        }
    }

    #[DataProvider('transitions')]
    public function testTransitions(PaymentStatus $from, string $action, PaymentStatus|string $expected): void
    {
        $payment = self::paymentIn($from);
        $before = self::snapshot($payment);

        if ($expected instanceof PaymentStatus) {
            self::act($payment, $action);
            self::assertSame($expected, $payment->status());
            self::assertEquals(match ($action) {
                'open' => [new PaymentWasRequested(self::ORDER, self::URL, self::limit())],
                'receive' => [new PaymentSucceeded(self::ORDER, 1600)],
                'receiveLate' => [new PaymentFailed(self::ORDER, FailureReason::Expired), new RefundIsDue(self::ORDER, self::BANK, 1600)],
                'decline' => [new PaymentFailed(self::ORDER, FailureReason::Declined)],
                'expire' => [new PaymentFailed(self::ORDER, FailureReason::Expired)],
                'abandon' => [new PaymentFailed(self::ORDER, FailureReason::Unreachable)],
                default => self::fail("$action ne change pas d'état."),
            }, $payment->pullEvents());

            return;
        }
        if ('remboursement' === $expected) {
            self::act($payment, $action);
            self::assertSame([$from, RefundStatus::Due], [$payment->status(), $payment->refund()]);
            self::assertEquals([new RefundIsDue(self::ORDER, self::BANK, 1600)], $payment->pullEvents());

            return;
        }
        if ('retenu' === $expected) {
            self::act($payment, $action);
            self::assertSame(PaymentStatus::Waiting, $payment->status());
            self::assertSame('learnAmount' === $action ? [1600, false] : [null, true], [$payment->cents(), $payment->isReserved()]);
            self::assertSame([], $payment->pullEvents());

            return;
        }
        if ('—' !== $expected) {
            try {
                self::act($payment, $action);
                self::fail("$expected attendu");
            } catch (\DomainException $refusal) {
                self::assertSame($expected, $refusal::class);
            }
        } else {
            self::act($payment, $action);
        }
        // Sans effet ou refusé : le paiement est intact.
        self::assertEquals($before, self::snapshot($payment));
    }

    /** Le webhook peut arriver avant que la réponse de la banque soit enregistrée. */
    public function testPaidBeforeTheBankAnswerIsRecorded(): void
    {
        $payment = self::paymentIn(PaymentStatus::Asked);

        self::act($payment, 'receive');
        self::act($payment, 'open');

        self::assertSame([PaymentStatus::Paid, RefundStatus::None, self::BANK], [$payment->status(), $payment->refund(), $payment->bankId()]);
        self::assertEquals([new PaymentSucceeded(self::ORDER, 1600)], $payment->pullEvents());
    }

    /** Un refus peut arriver avant la réponse à notre demande : il dit lui-même de quel paiement il parle. */
    public function testARefusalNotesTheBankIdentifier(): void
    {
        self::assertSame(self::BANK, self::after('learnAmount', 'learnReservation', 'decline')->bankId());
        self::assertSame(self::BANK, self::after('learnAmount', 'learnReservation', 'abandon', 'decline')->bankId());
    }

    /** La banque a répondu après l'abandon : son identifiant est gardé, pour un éventuel remboursement. */
    public function testTheBankIdentifierIsNotedAfterAnAbandon(): void
    {
        $payment = self::paymentIn(PaymentStatus::Asked);
        self::act($payment, 'abandon');
        self::assertNull($payment->bankId());
        $payment->pullEvents();

        self::act($payment, 'open');

        self::assertSame(self::BANK, $payment->bankId());
        self::assertSame([], $payment->pullEvents());
    }

    /**
     * La seconde est l'unité : celle de la limite est comprise tout entière.
     *
     * @return iterable<string, array{string, PaymentStatus}>
     */
    public static function limits(): iterable
    {
        yield 'bien avant' => ['2026-12-28 12:01:00 UTC', PaymentStatus::Paid];
        yield 'à la limite' => ['2026-12-28 12:15:00 UTC', PaymentStatus::Paid];
        yield 'à la limite, heure de Paris' => ['2026-12-28 13:15:00 Europe/Paris', PaymentStatus::Paid];
        yield 'dans la seconde de la limite' => ['2026-12-28 12:15:00.999999 UTC', PaymentStatus::Paid];
        yield 'une seconde après' => ['2026-12-28 12:15:01 UTC', PaymentStatus::Failed];
    }

    #[DataProvider('limits')]
    public function testTheDeadline(string $paidAt, PaymentStatus $expected): void
    {
        $payment = self::paymentIn(PaymentStatus::Open);

        $payment->receive(self::BANK, 1600, new \DateTimeImmutable($paidAt));

        self::assertSame($expected, $payment->status());
        self::assertSame(PaymentStatus::Paid === $expected ? RefundStatus::None : RefundStatus::Due, $payment->refund());
    }

    /** L'échec commence exactement où le paiement n'est plus accepté : ni trou, ni recouvrement. */
    #[DataProvider('limits')]
    public function testExpiringFollowsTheSameLimit(string $now, PaymentStatus $whenPaidThen): void
    {
        $payment = self::paymentIn(PaymentStatus::Open);

        $payment->expire(new \DateTimeImmutable($now));

        self::assertSame(PaymentStatus::Paid === $whenPaidThen ? PaymentStatus::Open : PaymentStatus::Failed, $payment->status());
    }

    /** L'heure du paiement compte, pas celle de l'annonce. Une fois l'échec décidé, elle ne compte plus. */
    public function testMoneyPaidInTimeButAnnouncedAfterTheFailureIsRefunded(): void
    {
        $payment = self::paymentIn(PaymentStatus::Open);
        self::act($payment, 'expire');
        $payment->pullEvents();

        self::act($payment, 'receive');

        self::assertSame(PaymentStatus::Failed, $payment->status());
        self::assertEquals([new RefundIsDue(self::ORDER, self::BANK, 1600)], $payment->pullEvents());
    }

    #[DataProvider('reasons')]
    public function testMoneyAfterAnyFailureIsRefundedOnce(FailureReason $reason): void
    {
        $payment = self::failedFor($reason);

        self::act($payment, 'receive');
        self::act($payment, 'receive');
        self::act($payment, 'receiveLate');

        self::assertSame([PaymentStatus::Failed, $reason, RefundStatus::Due], [$payment->status(), $payment->reason(), $payment->refund()]);
        self::assertEquals([new RefundIsDue(self::ORDER, self::BANK, 1600)], $payment->pullEvents());

        $payment->refunded();
        self::act($payment, 'receive');
        $payment->refunded();

        self::assertSame(RefundStatus::Done, $payment->refund());
        self::assertEquals([new PaymentWasRefunded(self::ORDER, 1600)], $payment->pullEvents());
    }

    /** @return iterable<string, array{FailureReason}> */
    public static function reasons(): iterable
    {
        foreach (FailureReason::cases() as $reason) {
            yield $reason->value => [$reason];
        }
    }

    public function testCancellingTwiceRefundsOnce(): void
    {
        $payment = self::paymentIn(PaymentStatus::Paid);

        $payment->cancel();
        $payment->cancel();
        $payment->refunded();
        $payment->cancel();

        self::assertSame([PaymentStatus::Paid, RefundStatus::Done], [$payment->status(), $payment->refund()]);
        self::assertEquals([new RefundIsDue(self::ORDER, self::BANK, 1600), new PaymentWasRefunded(self::ORDER, 1600)], $payment->pullEvents());
    }

    /** @return iterable<string, array{PaymentStatus}> */
    public static function statuses(): iterable
    {
        foreach (PaymentStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('statuses')]
    public function testARefundNobodyAskedForIsAnAnomaly(PaymentStatus $status): void
    {
        $payment = self::paymentIn($status);
        $before = self::snapshot($payment);

        try {
            $payment->refunded();
            self::fail('Remboursement accepté.');
        } catch (\DomainException) {
            self::assertEquals($before, self::snapshot($payment));
        }
    }

    /** @return iterable<string, array{PaymentStatus, int}> */
    public static function wrongAmounts(): iterable
    {
        foreach ([PaymentStatus::Asked, PaymentStatus::Open, PaymentStatus::Paid, PaymentStatus::Failed] as $status) {
            yield "$status->value, un centime de moins" => [$status, 1599];
            yield "$status->value, un centime de plus" => [$status, 1601];
        }
    }

    #[DataProvider('wrongAmounts')]
    public function testAnotherAmountIsRefused(PaymentStatus $status, int $cents): void
    {
        $payment = self::paymentIn($status);
        $before = self::snapshot($payment);

        try {
            $payment->receive(self::BANK, $cents, self::limit());
            self::fail('Montant accepté.');
        } catch (WrongAmount) {
            self::assertEquals($before, self::snapshot($payment));
        }
    }

    /** Une commande n'a qu'un paiement à la banque : un autre identifiant ferait rembourser le mauvais. */
    #[TestWith([PaymentStatus::Open, 'open'])]
    #[TestWith([PaymentStatus::Open, 'receive'])]
    #[TestWith([PaymentStatus::Open, 'decline'])]
    #[TestWith([PaymentStatus::Paid, 'open'])]
    #[TestWith([PaymentStatus::Paid, 'receive'])]
    #[TestWith([PaymentStatus::Paid, 'decline'])]
    #[TestWith([PaymentStatus::Failed, 'open'])]
    #[TestWith([PaymentStatus::Failed, 'receive'])]
    #[TestWith([PaymentStatus::Failed, 'decline'])]
    public function testAnotherBankPaymentIsAnAnomaly(PaymentStatus $status, string $action): void
    {
        $payment = self::paymentIn($status);
        $before = self::snapshot($payment);

        try {
            match ($action) {
                'open' => $payment->open('banque-2', self::URL),
                'receive' => $payment->receive('banque-2', 1600, self::limit()),
                default => $payment->decline('banque-2'),
            };
            self::fail('Autre paiement accepté.');
        } catch (ContradictoryAnswer) {
            self::assertEquals($before, self::snapshot($payment));
        }
    }

    /** @return iterable<string, array{PaymentStatus, \Closure(Payment): void}> */
    public static function meaninglessValues(): iterable
    {
        yield 'montant nul' => [PaymentStatus::Waiting, static fn (Payment $payment) => $payment->learnAmount(0, self::limit())];
        yield 'paiement sans identifiant' => [PaymentStatus::Asked, static fn (Payment $payment) => $payment->open('', self::URL)];
        yield 'paiement sans adresse' => [PaymentStatus::Asked, static fn (Payment $payment) => $payment->open(self::BANK, '')];
        yield 'argent sans identifiant' => [PaymentStatus::Asked, static fn (Payment $payment) => $payment->receive('', 1600, self::limit())];
    }

    /** @param \Closure(Payment): void $action */
    #[DataProvider('meaninglessValues')]
    public function testAMeaninglessValueChangesNothing(PaymentStatus $status, \Closure $action): void
    {
        $payment = self::paymentIn($status);
        $before = self::snapshot($payment);

        try {
            $action($payment);
            self::fail('Valeur acceptée.');
        } catch (\InvalidArgumentException) {
            self::assertEquals($before, self::snapshot($payment));
        }
    }

    /** @return iterable<string, array{\Closure(): object}> */
    public static function impossibleEvents(): iterable
    {
        yield 'demande sans commande' => [static fn () => new BankMustBeAsked('', 1600, self::limit())];
        yield 'demande gratuite' => [static fn () => new BankMustBeAsked(self::ORDER, 0, self::limit())];
        yield 'page sans commande' => [static fn () => new PaymentWasRequested('', self::URL, self::limit())];
        yield 'page sans adresse' => [static fn () => new PaymentWasRequested(self::ORDER, '', self::limit())];
        yield 'réussite sans commande' => [static fn () => new PaymentSucceeded('', 1600)];
        yield 'réussite gratuite' => [static fn () => new PaymentSucceeded(self::ORDER, 0)];
        yield 'échec sans commande' => [static fn () => new PaymentFailed('', FailureReason::Declined)];
        yield 'remboursement dû sans commande' => [static fn () => new RefundIsDue('', self::BANK, 1600)];
        yield 'remboursement dû sans paiement' => [static fn () => new RefundIsDue(self::ORDER, '', 1600)];
        yield 'remboursement dû gratuit' => [static fn () => new RefundIsDue(self::ORDER, self::BANK, 0)];
        yield 'remboursement fait sans commande' => [static fn () => new PaymentWasRefunded('', 1600)];
        yield 'remboursement fait gratuit' => [static fn () => new PaymentWasRefunded(self::ORDER, 0)];
    }

    /** @param \Closure(): object $make */
    #[DataProvider('impossibleEvents')]
    public function testAnImpossibleEventCannotBeBuilt(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    /** Une garde trop stricte serait vue ici. */
    public function testOneCentIsEnough(): void
    {
        $payment = Payment::start(self::ORDER);
        $payment->learnAmount(1, self::limit());
        $payment->learnReservation(self::limit());
        $payment->receive(self::BANK, 1, self::limit());
        $payment->cancel();
        $payment->refunded();

        self::assertSame([1, RefundStatus::Done], [$payment->cents(), $payment->refund()]);
        self::assertSame(1, self::restore(['cents' => 1])->cents());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function corruptedPayments(): iterable
    {
        $bank = ['bankId' => self::BANK];
        $failed = ['status' => PaymentStatus::Failed, 'reason' => FailureReason::Declined];

        yield 'sans commande' => [['orderId' => '']];
        yield 'montant nul' => [['cents' => 0]];
        yield 'en attente, mais tout est connu' => [['status' => PaymentStatus::Waiting, 'deadline' => null]];
        yield 'en attente avec une date limite' => [['status' => PaymentStatus::Waiting, 'reserved' => false]];
        yield 'en attente avec un paiement' => [['status' => PaymentStatus::Waiting, 'reserved' => false, 'deadline' => null] + $bank];
        yield 'demandé sans montant' => [['cents' => null]];
        yield 'demandé sans réservation' => [['reserved' => false]];
        yield 'demandé sans date limite' => [['deadline' => null]];
        yield 'demandé avec un paiement' => [$bank];
        yield 'demandé avec une raison' => [['reason' => FailureReason::Declined]];
        yield 'à payer sans paiement' => [['status' => PaymentStatus::Open]];
        yield 'paiement vide' => [['status' => PaymentStatus::Open, 'bankId' => '']];
        yield 'à payer et remboursé' => [['status' => PaymentStatus::Open, 'refund' => RefundStatus::Due] + $bank];
        yield 'payé sans paiement' => [['status' => PaymentStatus::Paid]];
        yield 'payé avec une raison' => [['status' => PaymentStatus::Paid, 'reason' => FailureReason::Expired] + $bank];
        yield 'échoué sans raison' => [['status' => PaymentStatus::Failed] + $bank];
        yield 'échoué sans date limite' => [['deadline' => null] + $failed + $bank];
        yield 'refusé sans paiement' => [$failed];
        yield 'délai dépassé sans paiement' => [['status' => PaymentStatus::Failed, 'reason' => FailureReason::Expired]];
        yield 'remboursement dû sans paiement' => [['reason' => FailureReason::Unreachable, 'refund' => RefundStatus::Due] + $failed];
        yield 'remboursement fait sans paiement' => [['reason' => FailureReason::Unreachable, 'refund' => RefundStatus::Done] + $failed];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('corruptedPayments')]
    public function testRestoreRefusesACorruptedPayment(array $changes): void
    {
        $this->expectException(CorruptedPayment::class);
        self::restore($changes);
    }

    /** Tous les états que l'ordre des messages permet, y compris les échecs où la banque n'a pas encore répondu. */
    public function testEveryReachedStateIsRestored(): void
    {
        $payments = [
            Payment::start(self::ORDER),
            self::after('learnAmount'),
            self::after('learnReservation'),
            ...array_map(self::paymentIn(...), PaymentStatus::cases()),
            self::after('learnAmount', 'learnReservation', 'decline'),
            self::after('learnAmount', 'learnReservation', 'decline', 'open'),
            self::after('learnAmount', 'learnReservation', 'decline', 'receive'),
            self::after('learnAmount', 'learnReservation', 'abandon'),
            self::after('learnAmount', 'learnReservation', 'abandon', 'open'),
            self::after('learnAmount', 'learnReservation', 'abandon', 'receive', 'refunded'),
            self::after('learnAmount', 'learnReservation', 'receiveLate'),
            self::after('learnAmount', 'learnReservation', 'receive', 'cancel'),
            self::after('learnAmount', 'learnReservation', 'receive', 'cancel', 'refunded'),
        ];

        foreach ($payments as $payment) {
            $payment->pullEvents();
            self::assertEquals($payment, self::copy($payment));
        }
    }

    private static function act(Payment $payment, string $action): void
    {
        match ($action) {
            'learnAmount' => $payment->learnAmount(1600, self::limit()),
            'learnReservation' => $payment->learnReservation(self::limit()),
            'open' => $payment->open(self::BANK, self::URL),
            'receive' => $payment->receive(self::BANK, 1600, self::limit()),
            'receiveLate' => $payment->receive(self::BANK, 1600, self::limit()->modify('+1 second')),
            'decline' => $payment->decline(self::BANK),
            'expireInTime' => $payment->expire(self::limit()),
            'expire' => $payment->expire(self::limit()->modify('+1 second')),
            'abandon' => $payment->abandon(),
            'cancel' => $payment->cancel(),
            'refunded' => $payment->refunded(),
            default => throw new \LogicException($action),
        };
    }

    private static function after(string ...$actions): Payment
    {
        $payment = Payment::start(self::ORDER);
        foreach ($actions as $action) {
            self::act($payment, $action);
        }
        $payment->pullEvents();

        return $payment;
    }

    private static function paymentIn(PaymentStatus $status): Payment
    {
        return match ($status) {
            PaymentStatus::Waiting => Payment::start(self::ORDER),
            PaymentStatus::Asked => self::after('learnAmount', 'learnReservation'),
            PaymentStatus::Open => self::after('learnAmount', 'learnReservation', 'open'),
            PaymentStatus::Paid => self::after('learnAmount', 'learnReservation', 'open', 'receive'),
            PaymentStatus::Failed => self::after('learnAmount', 'learnReservation', 'open', 'decline'),
        };
    }

    private static function failedFor(FailureReason $reason): Payment
    {
        return match ($reason) {
            FailureReason::Declined => self::after('learnAmount', 'learnReservation', 'open', 'decline'),
            FailureReason::Expired => self::after('learnAmount', 'learnReservation', 'open', 'expire'),
            FailureReason::Unreachable => self::after('learnAmount', 'learnReservation', 'abandon'),
        };
    }

    /** @param array<string, mixed> $changes par rapport à un paiement demandé à la banque */
    private static function restore(array $changes = []): Payment
    {
        return Payment::restore(...array_replace([
            'orderId' => self::ORDER,
            'status' => PaymentStatus::Asked,
            'cents' => 1600,
            'reserved' => true,
            'deadline' => self::limit(),
            'bankId' => null,
            'reason' => null,
            'refund' => RefundStatus::None,
        ], $changes));
    }

    private static function copy(Payment $payment): Payment
    {
        return Payment::restore($payment->orderId, $payment->status(), $payment->cents(), $payment->isReserved(), $payment->deadline(), $payment->bankId(), $payment->reason(), $payment->refund());
    }

    /** @return list<mixed> tout ce qu'une action pourrait changer */
    private static function snapshot(Payment $payment): array
    {
        return [$payment->status(), $payment->cents(), $payment->isReserved(), $payment->deadline(), $payment->bankId(), $payment->reason(), $payment->refund(), (clone $payment)->pullEvents()];
    }

    private static function limit(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-28 12:15:00 UTC');
    }
}
