<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.requested.v1')]
final readonly class PaymentRequested
{
    public function __construct(
        public string $orderId,
        public string $url,
        public \DateTimeImmutable $deadline,
    ) {
    }
}
