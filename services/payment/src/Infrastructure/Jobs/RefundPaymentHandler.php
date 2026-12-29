<?php

namespace App\Infrastructure\Jobs;

use App\Application\CallBank;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'job.bus')]
final readonly class RefundPaymentHandler
{
    public function __construct(private CallBank $callBank)
    {
    }

    public function __invoke(RefundPayment $job): void
    {
        $this->callBank->refund($job->orderId, $job->bankId, $job->amountCents);
    }
}
