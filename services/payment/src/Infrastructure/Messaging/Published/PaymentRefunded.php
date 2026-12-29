<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.refunded.v1')]
final readonly class PaymentRefunded implements Event
{
    public function __construct(
        public string $orderId,
        public int $amountCents,
    ) {
    }
}
