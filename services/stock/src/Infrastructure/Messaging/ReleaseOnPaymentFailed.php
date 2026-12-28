<?php

namespace App\Infrastructure\Messaging;

use App\Application\ReleaseStock;
use App\Infrastructure\Messaging\Incoming\PaymentFailed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReleaseOnPaymentFailed
{
    public function __construct(private ReleaseStock $releaseStock)
    {
    }

    public function __invoke(PaymentFailed $message): void
    {
        ($this->releaseStock)($message->orderId);
    }
}
