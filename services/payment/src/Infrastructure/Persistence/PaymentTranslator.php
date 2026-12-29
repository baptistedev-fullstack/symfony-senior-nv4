<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Payment;

final readonly class PaymentTranslator
{
    public function toDomain(PaymentRecord $record): Payment
    {
        return Payment::restore(
            $record->orderId,
            $record->status,
            $record->cents,
            $record->reserved,
            $record->deadline,
            $record->bankId,
            $record->reason,
            $record->refund,
        );
    }

    public function copy(Payment $payment, PaymentRecord $record): void
    {
        $record->orderId = $payment->orderId;
        $record->status = $payment->status();
        $record->cents = $payment->cents();
        $record->reserved = $payment->isReserved();
        $record->deadline = $payment->deadline();
        $record->bankId = $payment->bankId();
        $record->reason = $payment->reason();
        $record->refund = $payment->refund();
    }
}
