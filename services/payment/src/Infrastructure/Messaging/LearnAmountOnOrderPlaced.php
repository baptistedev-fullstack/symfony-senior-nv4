<?php

namespace App\Infrastructure\Messaging;

use App\Application\PreparePayment;
use App\Infrastructure\Messaging\Incoming\OrderPlaced;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class LearnAmountOnOrderPlaced
{
    public function __construct(private PreparePayment $preparePayment)
    {
    }

    public function __invoke(OrderPlaced $message): void
    {
        $this->preparePayment->amount($message->orderId, $message->totalCents);
    }
}
