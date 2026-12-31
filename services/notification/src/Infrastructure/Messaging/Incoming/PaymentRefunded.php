<?php

namespace App\Infrastructure\Messaging\Incoming;

use App\Infrastructure\Messaging\AboutAnOrder;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.refunded.v1')]
final readonly class PaymentRefunded implements AboutAnOrder
{
    public function __construct(
        public string $orderId,
        public int $amountCents,
    ) {
    }
}
