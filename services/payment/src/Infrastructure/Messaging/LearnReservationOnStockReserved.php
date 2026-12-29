<?php

namespace App\Infrastructure\Messaging;

use App\Application\PreparePayment;
use App\Infrastructure\Messaging\Incoming\StockReserved;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class LearnReservationOnStockReserved
{
    public function __construct(private PreparePayment $preparePayment)
    {
    }

    public function __invoke(StockReserved $message): void
    {
        $this->preparePayment->reservation($message->orderId);
    }
}
