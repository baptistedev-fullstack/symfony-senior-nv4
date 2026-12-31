<?php

namespace App\Infrastructure\Jobs;

use App\Application\SettlePayment;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'job.bus')]
final readonly class AbandonPaymentHandler
{
    public function __construct(private SettlePayment $settlePayment)
    {
    }

    public function __invoke(AbandonPayment $job): void
    {
        $this->settlePayment->abandoned($job->orderId);
    }
}
