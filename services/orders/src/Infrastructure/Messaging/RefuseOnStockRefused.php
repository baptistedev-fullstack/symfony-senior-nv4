<?php

namespace App\Infrastructure\Messaging;

use App\Application\FollowOrder;
use App\Domain\Shortage;
use App\Infrastructure\Messaging\Incoming\MissingItem;
use App\Infrastructure\Messaging\Incoming\StockRefused;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RefuseOnStockRefused
{
    public function __construct(private FollowOrder $followOrder)
    {
    }

    public function __invoke(StockRefused $message): void
    {
        $this->followOrder->stockRefused($message->orderId, array_map(
            static fn (MissingItem $item): Shortage => new Shortage($item->ref, $item->wanted, $item->available),
            $message->shortages,
        ));
    }
}
