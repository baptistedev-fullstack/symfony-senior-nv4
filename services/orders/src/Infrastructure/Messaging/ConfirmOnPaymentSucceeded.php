<?php

namespace App\Infrastructure\Messaging;

use App\Application\FollowOrder;
use App\Infrastructure\Messaging\Incoming\PaymentSucceeded;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ConfirmOnPaymentSucceeded
{
    public function __construct(private FollowOrder $followOrder)
    {
    }

    public function __invoke(PaymentSucceeded $message): void
    {
        $this->followOrder->paid($message->orderId);
    }
}
