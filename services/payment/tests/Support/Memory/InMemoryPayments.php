<?php

namespace App\Tests\Support\Memory;

use App\Application\PaymentNotFound;
use App\Application\Payments;
use App\Domain\Payment;

final class InMemoryPayments implements Payments
{
    /** @var array<string, Payment> */
    private array $payments = [];

    public function __construct(private readonly InMemoryTransaction $transaction)
    {
    }

    public function getForChange(string $orderId): Payment
    {
        $this->transaction->requireOpen('lock payment');

        return self::copy($this->payments[$orderId] ?? throw new PaymentNotFound($orderId));
    }

    public function getOrStartForChange(string $orderId): Payment
    {
        $this->transaction->requireOpen('lock payment');

        return self::copy($this->payments[$orderId] ??= Payment::start($orderId));
    }

    public function save(Payment $payment): void
    {
        $this->transaction->requireOpen('save payment');
        if (!isset($this->payments[$payment->orderId])) {
            throw new \LogicException("Le paiement de {$payment->orderId} n'existe pas.");
        }
        $this->payments[$payment->orderId] = self::copy($payment);
    }

    private static function copy(Payment $payment): Payment
    {
        return Payment::restore($payment->orderId, $payment->status(), $payment->cents(), $payment->isReserved(), $payment->deadline(), $payment->bankId(), $payment->reason(), $payment->refund());
    }
}
