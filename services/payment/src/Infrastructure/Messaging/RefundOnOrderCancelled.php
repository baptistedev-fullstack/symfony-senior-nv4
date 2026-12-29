<?php

namespace App\Infrastructure\Messaging;

use App\Application\SettlePayment;
use App\Infrastructure\Messaging\Incoming\OrderCancelled;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RefundOnOrderCancelled
{
    public function __construct(private SettlePayment $settlePayment)
    {
    }

    public function __invoke(OrderCancelled $message): void
    {
        $this->settlePayment->cancelled($message->orderId);
    }
}
