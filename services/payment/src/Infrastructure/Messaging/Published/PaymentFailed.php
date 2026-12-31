<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.failed.v1')]
final readonly class PaymentFailed implements Event
{
    public function __construct(
        public string $orderId,
        public string $reason,
    ) {
    }
}
