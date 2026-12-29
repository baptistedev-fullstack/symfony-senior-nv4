<?php

namespace App\Application;

use Psr\Clock\ClockInterface;

/**
 * Réunit le montant, venu de Commande, et la réservation, venue de Stock. Le second des deux fait interroger la banque.
 */
final readonly class PreparePayment
{
    public function __construct(
        private Payments $payments,
        private PaymentEvents $events,
        private Transaction $transaction,
        private ClockInterface $clock,
        private PaymentDelay $delay,
    ) {
    }

    public function amount(string $orderId, int $cents): void
    {
        $this->transaction->run(function () use ($orderId, $cents): void {
            $payment = $this->payments->getOrStartForChange($orderId);
            $payment->learnAmount($cents, $this->delay->deadline($this->clock->now()));
            $this->payments->save($payment);
            $this->events->publish(...$payment->pullEvents());
        });
    }

    public function reservation(string $orderId): void
    {
        $this->transaction->run(function () use ($orderId): void {
            $payment = $this->payments->getOrStartForChange($orderId);
            $payment->learnReservation($this->delay->deadline($this->clock->now()));
            $this->payments->save($payment);
            $this->events->publish(...$payment->pullEvents());
        });
    }
}
