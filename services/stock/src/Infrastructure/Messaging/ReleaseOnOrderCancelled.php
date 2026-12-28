<?php

namespace App\Infrastructure\Messaging;

use App\Application\ReleaseStock;
use App\Infrastructure\Messaging\Incoming\OrderCancelled;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReleaseOnOrderCancelled
{
    public function __construct(private ReleaseStock $releaseStock)
    {
    }

    public function __invoke(OrderCancelled $message): void
    {
        ($this->releaseStock)($message->orderId);
    }
}
