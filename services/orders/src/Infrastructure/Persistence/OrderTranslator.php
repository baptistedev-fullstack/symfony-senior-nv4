<?php

// Le JSON de la base n'est pas typé : sans cela, PHP transformerait 2.5 ou "2" en quantité, sans rien dire.
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\CorruptedOrder;
use App\Domain\Money;
use App\Domain\Order;
use App\Domain\OrderLine;
use App\Domain\PaymentRequest;
use App\Domain\Refund;
use App\Domain\Shortage;

final readonly class OrderTranslator
{
    public function toDomain(OrderRecord $record): Order
    {
        return Order::restore(
            $record->id,
            $record->reference,
            $record->formId,
            array_map(static fn (array $line): OrderLine => new OrderLine($line['ref'], $line['name'], Money::ofCents($line['cents']), $line['quantity']), $record->lines),
            Money::ofCents($record->totalCents),
            $record->placedAt,
            $record->status,
            self::paymentRequest($record),
            $record->reason,
            array_map(static fn (array $shortage): Shortage => new Shortage(...$shortage), $record->shortages),
            self::refund($record),
        );
    }

    public function copy(Order $order, OrderRecord $record): void
    {
        $record->id = $order->id;
        $record->reference = $order->reference;
        $record->formId = $order->formId;
        $record->lines = array_map(static fn (OrderLine $line): array => ['ref' => $line->ref, 'name' => $line->name, 'cents' => $line->unitPrice->cents, 'quantity' => $line->quantity], $order->lines);
        $record->totalCents = $order->total()->cents;
        $record->placedAt = $order->placedAt;
        $record->status = $order->status();
        $record->paymentUrl = $order->paymentRequest()?->url;
        $record->paymentDeadline = $order->paymentRequest()?->deadline;
        $record->reason = $order->reason();
        $record->shortages = array_map(static fn (Shortage $shortage): array => ['ref' => $shortage->ref, 'wanted' => $shortage->wanted, 'available' => $shortage->available], $order->shortages());
        $record->refundedCents = $order->refund()?->cents;
        $record->refundedAt = $order->refund()?->at;
    }

    // Une moitié de paire serait ignorée sans ces contrôles.
    private static function paymentRequest(OrderRecord $record): ?PaymentRequest
    {
        if (null !== $record->paymentUrl && null !== $record->paymentDeadline) {
            return new PaymentRequest($record->paymentUrl, $record->paymentDeadline);
        }

        return null === $record->paymentUrl && null === $record->paymentDeadline ? null : throw new CorruptedOrder('Une demande de paiement a une adresse et une date limite.');
    }

    private static function refund(OrderRecord $record): ?Refund
    {
        if (null !== $record->refundedCents && null !== $record->refundedAt) {
            return new Refund($record->refundedCents, $record->refundedAt);
        }

        return null === $record->refundedCents && null === $record->refundedAt ? null : throw new CorruptedOrder('Un remboursement a un montant et une date.');
    }
}
