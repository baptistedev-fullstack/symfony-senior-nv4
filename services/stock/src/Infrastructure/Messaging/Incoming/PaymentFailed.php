<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Quelle que soit la raison, les articles sont rendus. */
#[AsMessage(serializedTypeName: 'payment.failed.v1')]
final readonly class PaymentFailed
{
    public function __construct(public string $orderId)
    {
    }
}
