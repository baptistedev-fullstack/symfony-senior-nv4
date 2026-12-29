<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.requested.v1')]
final readonly class PaymentRequested implements Event
{
    public function __construct(
        public string $orderId,
        public string $url,
        public \DateTimeImmutable $deadline,
    ) {
    }
}
