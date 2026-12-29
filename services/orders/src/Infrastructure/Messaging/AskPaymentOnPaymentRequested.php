<?php

namespace App\Infrastructure\Messaging;

use App\Application\FollowOrder;
use App\Infrastructure\Messaging\Incoming\PaymentRequested;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AskPaymentOnPaymentRequested
{
    public function __construct(private FollowOrder $followOrder)
    {
    }

    public function __invoke(PaymentRequested $message): void
    {
        $this->followOrder->paymentRequested($message->orderId, $message->url, $message->deadline);
    }
}
