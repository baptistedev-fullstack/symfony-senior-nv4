<?php

namespace App\Tests\Application;

use App\Application\PaymentDelay;
use App\Application\PaymentNotFound;
use App\Application\PreparePayment;
use App\Application\SettlePayment;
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
use App\Tests\Support\Memory\FrozenClock;
use App\Tests\Support\Memory\InMemoryPaymentEvents;
use App\Tests\Support\Memory\InMemoryPayments;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PaymentUseCasesTest extends TestCase
{
    private InMemoryTransaction $transaction;
    private InMemoryPayments $payments;
    private InMemoryPaymentEvents $events;
    private FrozenClock $clock;
    private PreparePayment $prepare;
    private SettlePayment $settle;

    protected function setUp(): void
    {
        $this->transaction = new InMemoryTransaction();
        $this->payments = new InMemoryPayments($this->transaction);
        $this->events = new InMemoryPaymentEvents($this->transaction);
        $this->clock = new FrozenClock('2026-12-28 12:00:00 UTC');
        $this->prepare = new PreparePayment($this->payments, $this->events, $this->transaction, $this->clock, new PaymentDelay('PT15M'));
        $this->settle = new SettlePayment($this->payments, $this->events, $this->transaction, $this->clock);
    }

    /** Le délai part de la seconde moitié : avant elle, la personne ne pouvait pas payer. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheBankIsAskedOnceBothFactsAreKnown(bool $amountFirst): void
    {
        $amountFirst ? $this->prepare->amount('1', 1600) : $this->prepare->reservation('1');
        self::assertSame([], $this->events->published);

        $this->clock->moveTo('2026-12-28 12:05:00 UTC');
        $amountFirst ? $this->prepare->reservation('1') : $this->prepare->amount('1', 1600);

        $deadline = new \DateTimeImmutable('2026-12-28 12:20:00 UTC');
        self::assertEquals([new BankMustBeAsked('1', 1600, $deadline)], $this->events->published);
        self::assertEquals([PaymentStatus::Asked, $deadline], [$this->read()->status(), $this->read()->deadline()]);
    }

    public function testAPaymentIsRequestedThenPaid(): void
    {
        $this->asked();

        $this->settle->opened('1', 'banque-1', 'http://banque/1');
        self::assertSame(PaymentStatus::Open, $this->read()->status());
        // Payé à la limite, annoncé une heure après : l'heure du paiement compte.
        $this->clock->moveTo('2026-12-28 13:15:00 UTC');
        $this->settle->received('1', 'banque-1', 1600, self::limit());

        self::assertSame(PaymentStatus::Paid, $this->read()->status());
        self::assertEquals([new PaymentWasRequested('1', 'http://banque/1', self::limit()), new PaymentSucceeded('1', 1600)], $this->events->published);
    }

    public function testACancelledPaymentIsRefunded(): void
    {
        $this->asked();
        $this->settle->received('1', 'banque-1', 1600, self::limit());
        $this->events->published = [];

        $this->settle->cancelled('1');
        self::assertSame(RefundStatus::Due, $this->read()->refund());
        $this->settle->refunded('1');

        self::assertSame(RefundStatus::Done, $this->read()->refund());
        self::assertEquals([new RefundIsDue('1', 'banque-1', 1600), new PaymentWasRefunded('1', 1600)], $this->events->published);
    }

    #[TestWith([FailureReason::Declined])]
    #[TestWith([FailureReason::Expired])]
    #[TestWith([FailureReason::Unreachable])]
    public function testAFailureIsSavedAndPublished(FailureReason $reason): void
    {
        $this->asked();
        if (FailureReason::Unreachable !== $reason) {
            $this->settle->opened('1', 'banque-1', 'http://banque/1');
        }
        $this->events->published = [];
        $this->clock->moveTo('2026-12-28 12:15:01 UTC');

        match ($reason) {
            FailureReason::Declined => $this->settle->declined('1', 'banque-1'),
            FailureReason::Expired => $this->settle->expired('1'),
            FailureReason::Unreachable => $this->settle->abandoned('1'),
        };

        self::assertSame([PaymentStatus::Failed, $reason], [$this->read()->status(), $this->read()->reason()]);
        self::assertEquals([new PaymentFailed('1', $reason)], $this->events->published);
        // Un paiement décidé ne demande pas d'autre contrôle.
        self::assertSame([], $this->events->checks);
    }

    public function testThePaymentDoesNotExpireBeforeItsTime(): void
    {
        $this->asked();
        $this->settle->opened('1', 'banque-1', 'http://banque/1');
        $this->clock->moveTo('2026-12-28 12:15:00 UTC');

        $this->settle->expired('1');

        self::assertSame(PaymentStatus::Open, $this->read()->status());
        self::assertEquals([['1', new \DateTimeImmutable('2026-12-28 12:15:00 UTC')]], $this->events->checks);
    }

    /** Chaque décision est prise sous verrou, puis enregistrée et publiée dans la même transaction. */
    #[TestWith(['prepare'])]
    #[TestWith(['settle'])]
    public function testThePaymentIsLockedBeforeDeciding(string $useCase): void
    {
        $this->asked();
        $this->transaction->journal = [];

        'prepare' === $useCase ? $this->prepare->amount('1', 1600) : $this->settle->declined('1', 'banque-1');

        self::assertSame(['lock payment', 'save payment', 'publish'], $this->transaction->journal);
    }

    /**
     * Seules la commande et la réservation font naître un paiement : le reste parle d'un paiement connu.
     *
     * @param list<mixed> $more
     */
    #[TestWith(['opened', ['banque-1', 'http://banque/1']])]
    #[TestWith(['received', ['banque-1', 1600, new \DateTimeImmutable('2026-12-28 12:15:00 UTC')]])]
    #[TestWith(['declined', ['banque-1']])]
    #[TestWith(['expired', []])]
    #[TestWith(['abandoned', []])]
    #[TestWith(['cancelled', []])]
    #[TestWith(['refunded', []])]
    public function testNothingIsSettledForAnUnknownOrder(string $action, array $more): void
    {
        try {
            $this->settle->{$action}('inconnue', ...$more);
            self::fail('Commande inconnue acceptée.');
        } catch (PaymentNotFound) {
            // Aucune ligne n'est créée au passage.
            $this->expectException(PaymentNotFound::class);
            $this->transaction->run(fn () => $this->payments->getForChange('inconnue'));
        }
    }

    /** Une annulation sans paiement est une anomalie : le message ne doit pas être oublié. */
    public function testCancellingAnUnpaidOrderIsAnError(): void
    {
        $this->asked();

        $this->expectException(\DomainException::class);
        $this->settle->cancelled('1');
    }

    private function asked(): void
    {
        $this->prepare->amount('1', 1600);
        $this->prepare->reservation('1');
        $this->events->published = [];
    }

    private function read(): Payment
    {
        return $this->transaction->run(fn (): Payment => $this->payments->getForChange('1'));
    }

    private static function limit(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-28 12:15:00 UTC');
    }
}
