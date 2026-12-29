<?php

namespace App\Tests\Contract;

use App\Application\PaymentNotFound;
use App\Application\Payments;
use App\Application\Transaction;
use App\Domain\Payment;
use App\Domain\PaymentStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ce que tout adaptateur de Payments doit faire. Il part vide.
 */
trait PaymentsContract
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const OTHER_ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16';

    abstract private function payments(): Payments;

    abstract private function transaction(): Transaction;

    /** @return iterable<string, array{\Closure(Payment): void}> */
    public static function histories(): iterable
    {
        // Une fraction de seconde, et une autre heure que l'UTC : la relecture doit rendre exactement ce qui a été enregistré.
        $deadline = new \DateTimeImmutable('2026-12-29 00:30:00.900000', new \DateTimeZone('Europe/Paris'));
        $asked = static function (Payment $payment) use ($deadline): void {
            $payment->learnAmount(1600, $deadline);
            $payment->learnReservation($deadline);
        };

        yield 'inconnu' => [static function (Payment $payment): void {}];
        yield 'montant seul' => [static fn (Payment $payment) => $payment->learnAmount(1600, $deadline)];
        yield 'réservation seule' => [static fn (Payment $payment) => $payment->learnReservation($deadline)];
        yield 'demandé' => [$asked];
        yield 'à payer' => [static function (Payment $payment) use ($asked): void {
            $asked($payment);
            $payment->open('banque-1', 'http://banque/1');
        }];
        yield 'injoignable' => [static function (Payment $payment) use ($asked): void {
            $asked($payment);
            $payment->abandon();
        }];
        yield 'annulé et remboursé' => [static function (Payment $payment) use ($asked, $deadline): void {
            $asked($payment);
            $payment->receive('banque-1', 1600, $deadline);
            $payment->cancel();
            $payment->refunded();
        }];
    }

    /** @param \Closure(Payment): void $history */
    #[DataProvider('histories')]
    public function testAPaymentComesBackIdentical(\Closure $history): void
    {
        $saved = $this->transaction()->run(function () use ($history): Payment {
            $payment = $this->payments()->getOrStartForChange(self::ORDER);
            $history($payment);
            $this->payments()->save($payment);
            $payment->pullEvents();

            return $payment;
        });

        self::assertEquals($saved, $this->read(self::ORDER));
    }

    public function testAChangeIsKeptOnlyWhenSaved(): void
    {
        $this->transaction()->run(fn () => $this->payments()->getOrStartForChange(self::ORDER)->learnAmount(1600, new \DateTimeImmutable()));

        self::assertNull($this->read(self::ORDER)->cents());
        self::assertSame(PaymentStatus::Waiting, $this->read(self::ORDER)->status());
    }

    /** Lire ne crée rien : une commande inconnue le reste. */
    public function testAnUnknownPaymentIsNotCreatedByReadingIt(): void
    {
        $this->transaction()->run(fn () => $this->payments()->getOrStartForChange(self::ORDER));

        for ($reading = 1; $reading <= 2; ++$reading) {
            try {
                $this->read(self::OTHER_ORDER);
                self::fail("Trouvé à la lecture $reading.");
            } catch (PaymentNotFound) {
            }
        }
        self::assertEquals(Payment::start(self::ORDER), $this->read(self::ORDER));
    }

    public function testAPaymentNeverReadCannotBeSaved(): void
    {
        $this->expectException(\LogicException::class);
        $this->transaction()->run(fn () => $this->payments()->save(Payment::start(self::ORDER)));
    }

    private function read(string $orderId): Payment
    {
        return $this->transaction()->run(fn (): Payment => $this->payments()->getForChange($orderId));
    }
}
