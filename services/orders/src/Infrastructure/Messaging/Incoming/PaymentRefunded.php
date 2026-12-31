<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.refunded.v1')]
final readonly class PaymentRefunded
{
    public function __construct(
        public string $orderId,
        public int $amountCents,
    ) {
    }
}
