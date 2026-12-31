<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.succeeded.v1')]
final readonly class PaymentSucceeded implements Event
{
    public function __construct(
        public string $orderId,
        public int $amountCents,
    ) {
    }
}
