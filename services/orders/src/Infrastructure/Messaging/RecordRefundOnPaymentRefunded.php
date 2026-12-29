<?php

namespace App\Infrastructure\Messaging;

use App\Application\FollowOrder;
use App\Infrastructure\Messaging\Incoming\PaymentRefunded;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordRefundOnPaymentRefunded
{
    public function __construct(private FollowOrder $followOrder)
    {
    }

    public function __invoke(PaymentRefunded $message): void
    {
        $this->followOrder->refunded($message->orderId, $message->amountCents);
    }
}
