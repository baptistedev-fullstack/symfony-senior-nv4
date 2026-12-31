<?php

namespace App\Application;

use App\Domain\Payment;
use App\Domain\PaymentStatus;
use Psr\Clock\ClockInterface;

/**
 * Reporte sur le paiement ce que disent la banque, l'horloge et le client. Chaque décision est prise sous verrou : entre
 * « payé » et « trop tard » au même instant, un seul gagne.
 */
final readonly class SettlePayment
{
    public function __construct(
        private Payments $payments,
        private PaymentEvents $events,
        private Transaction $transaction,
        private ClockInterface $clock,
    ) {
    }

    public function opened(string $orderId, string $bankId, string $url): void
    {
        $this->update($orderId, static fn (Payment $payment) => $payment->open($bankId, $url));
    }

    public function received(string $orderId, string $bankId, int $cents, \DateTimeImmutable $paidAt): void
    {
        $this->update($orderId, static fn (Payment $payment) => $payment->receive($bankId, $cents, $paidAt));
    }

    public function declined(string $orderId, string $bankId): void
    {
        $this->update($orderId, static fn (Payment $payment) => $payment->decline($bankId));
    }

    /** Le délai est peut-être dépassé : c'est l'heure lue sous verrou qui le dit. */
    public function expired(string $orderId): void
    {
        $this->update($orderId, function (Payment $payment): void {
            $payment->expire($this->clock->now());
            // Encore ouvert : l'horloge dit que la limite n'est pas passée. Sans autre contrôle, rien ne le fermerait.
            if (PaymentStatus::Open === $payment->status() && null !== $payment->deadline()) {
                $this->events->checkDeadlineAgain($payment->orderId, $payment->deadline());
            }
        });
    }

    public function abandoned(string $orderId): void
    {
        $this->update($orderId, static fn (Payment $payment) => $payment->abandon());
    }

    public function cancelled(string $orderId): void
    {
        $this->update($orderId, static fn (Payment $payment) => $payment->cancel());
    }

    public function refunded(string $orderId): void
    {
        $this->update($orderId, static fn (Payment $payment) => $payment->refunded());
    }

    /**
     * @param \Closure(Payment): void $change
     */
    private function update(string $orderId, \Closure $change): void
    {
        $this->transaction->run(function () use ($orderId, $change): void {
            $payment = $this->payments->getForChange($orderId);
            $change($payment);
            $this->payments->save($payment);
            $this->events->publish(...$payment->pullEvents());
        });
    }
}
