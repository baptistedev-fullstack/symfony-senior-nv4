<?php

namespace App\Infrastructure\Messaging;

use App\Application\FollowOrder;
use App\Infrastructure\Messaging\Incoming\PaymentFailed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RefuseOnPaymentFailed
{
    public function __construct(private FollowOrder $followOrder)
    {
    }

    public function __invoke(PaymentFailed $message): void
    {
        $this->followOrder->paymentFailed($message->orderId, $message->reason);
    }
}
