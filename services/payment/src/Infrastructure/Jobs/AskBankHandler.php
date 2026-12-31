<?php

namespace App\Infrastructure\Jobs;

use App\Application\CallBank;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'job.bus')]
final readonly class AskBankHandler
{
    public function __construct(private CallBank $callBank)
    {
    }

    public function __invoke(AskBank $job): void
    {
        $this->callBank->ask($job->orderId, $job->amountCents, $job->deadline);
    }
}
