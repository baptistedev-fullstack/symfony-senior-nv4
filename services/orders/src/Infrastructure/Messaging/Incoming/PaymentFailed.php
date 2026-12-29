<?php

namespace App\Infrastructure\Messaging\Incoming;

use App\Domain\RefusalReason;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(serializedTypeName: 'payment.failed.v1')]
final readonly class PaymentFailed
{
    public function __construct(
        public string $orderId,
        public RefusalReason $reason,
    ) {
    }
}
