<?php

namespace App\Infrastructure\Jobs;

use App\Application\SettlePayment;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'job.bus')]
final readonly class CheckDeadlineHandler
{
    public function __construct(private SettlePayment $settlePayment)
    {
    }

    public function __invoke(CheckDeadline $job): void
    {
        $this->settlePayment->expired($job->orderId);
    }
}
